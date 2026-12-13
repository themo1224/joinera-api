<?php

namespace App\Services\Gmx;

use App\Exceptions\MailboxAuthFailedException;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Minimal IMAP client for GMX login + inbox fetch (no HTTP APIs).
 * Correctly reads IMAP literals ({N} + N bytes) so BODY fetches do not break the stream.
 */
class MinimalImapClient
{
    /**
     * @return resource
     */
    public function connect(string $host, int $port, string $encryption)
    {
        $encryption = strtolower(trim($encryption));
        $errors = [];

        // Implicit SSL (993) is often blocked by local firewalls/VPNs; fall back to STARTTLS on 143.
        if (in_array($encryption, ['ssl', 'tls'], true)) {
            try {
                return $this->connectImplicitSsl($host, $port > 0 ? $port : 993);
            } catch (RuntimeException $exception) {
                $errors[] = $exception->getMessage();
                Log::warning('gmx.imap.ssl_connect_failed', [
                    'host' => $host,
                    'port' => $port,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        if (in_array($encryption, ['ssl', 'tls', 'starttls'], true)) {
            $startTlsPort = $encryption === 'starttls' && $port > 0 ? $port : 143;
            $lastStartTlsError = null;

            for ($attempt = 1; $attempt <= 3; $attempt++) {
                try {
                    return $this->connectWithStartTls($host, $startTlsPort);
                } catch (RuntimeException $exception) {
                    $lastStartTlsError = $exception->getMessage();
                    Log::warning('gmx.imap.starttls_attempt_failed', [
                        'attempt' => $attempt,
                        'error' => $lastStartTlsError,
                    ]);
                    usleep(350_000);
                }
            }

            if ($lastStartTlsError !== null) {
                $errors[] = $lastStartTlsError;
            }
        }

        throw new RuntimeException(
            'IMAP connect failed: '.($errors !== [] ? implode(' | ', $errors) : "unsupported encryption [{$encryption}]"),
        );
    }

    /**
     * @return resource
     */
    private function connectImplicitSsl(string $host, int $port)
    {
        $remote = sprintf('ssl://%s:%d', $host, $port);
        $socket = @stream_socket_client(
            $remote,
            $errno,
            $errstr,
            20,
            STREAM_CLIENT_CONNECT,
            $this->sslContext($host),
        );

        if ($socket === false) {
            throw new RuntimeException("IMAP SSL connect failed: {$errstr} ({$errno})");
        }

        stream_set_timeout($socket, 90);
        $banner = $this->readLineOrNull($socket);

        if ($banner === null) {
            fclose($socket);
            throw new RuntimeException('IMAP SSL connected but greeting was not received (port 993 may be blocked).');
        }

        return $socket;
    }

    /**
     * @return resource
     */
    private function connectWithStartTls(string $host, int $port)
    {
        $remote = sprintf('tcp://%s:%d', $host, $port);
        $socket = @stream_socket_client(
            $remote,
            $errno,
            $errstr,
            20,
            STREAM_CLIENT_CONNECT,
            $this->sslContext($host),
        );

        if ($socket === false) {
            throw new RuntimeException("IMAP STARTTLS TCP connect failed: {$errstr} ({$errno})");
        }

        stream_set_timeout($socket, 90);
        $banner = $this->readLineOrNull($socket);

        if ($banner === null) {
            fclose($socket);
            throw new RuntimeException('IMAP STARTTLS greeting was not received.');
        }

        $tag = 'A000';
        $this->write($socket, "{$tag} STARTTLS");
        $response = $this->readUntilTagged($socket, $tag);

        if (! str_contains(strtoupper($response), "{$tag} OK")) {
            fclose($socket);
            throw new RuntimeException('IMAP STARTTLS negotiation failed.');
        }

        // Windows PHP OpenSSL: unrestricted TLS_CLIENT succeeds where TLSv1_2-only often fails.
        $crypto = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);

        if ($crypto !== true) {
            fclose($socket);
            throw new RuntimeException('IMAP STARTTLS TLS handshake failed.');
        }

        // enable_crypto can return true while the session is already dead — probe with NOOP.
        try {
            $tag = 'A000N';
            $this->write($socket, "{$tag} NOOP");
            $noop = $this->readUntilTagged($socket, $tag);
            if (! str_contains(strtoupper($noop), "{$tag} OK")) {
                throw new RuntimeException('IMAP STARTTLS NOOP failed.');
            }
        } catch (RuntimeException $exception) {
            fclose($socket);
            throw new RuntimeException(
                'IMAP STARTTLS connected but session died (firewall/proxy/TLS). '.$exception->getMessage(),
                0,
                $exception,
            );
        }

        return $socket;
    }

    /**
     * @return resource
     */
    private function sslContext(string $host)
    {
        return stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $host,
                'SNI_enabled' => true,
            ],
        ]);
    }

    /**
     * @param  resource  $socket
     */
    private function readLineOrNull($socket): ?string
    {
        $line = @fgets($socket);

        if ($line === false) {
            return null;
        }

        return rtrim($line, "\r\n");
    }

    /**
     * @param  resource  $socket
     */
    public function login($socket, string $address, string $password): void
    {
        $tag = 'A001';
        $this->write($socket, sprintf(
            '%s LOGIN %s %s',
            $tag,
            $this->quote($address),
            $this->quote($password),
        ));

        $response = $this->readUntilTagged($socket, $tag);

        if (! str_contains(strtoupper($response), "{$tag} OK")) {
            throw new MailboxAuthFailedException('gmx_auth_failed');
        }
    }

    /**
     * @param  resource  $socket
     * @return list<array{
     *     provider_message_id: string,
     *     from_address: string,
     *     to_address: string,
     *     subject: string,
     *     body_text: string|null,
     *     body_html: string|null,
     *     received_at: string|null,
     *     attachments: list<array{section:string,filename:string,mime:string,contents:string}>
     * }>
     */
    public function selectInbox($socket): void
    {
        $tagSelect = 'A002';
        $this->write($socket, "{$tagSelect} SELECT INBOX");
        try {
            $selectResponse = $this->readUntilTagged($socket, $tagSelect);
        } catch (RuntimeException $exception) {
            throw new RuntimeException('IMAP SELECT read failed: '.$exception->getMessage(), 0, $exception);
        }

        if (! str_contains(strtoupper($selectResponse), "{$tagSelect} OK")) {
            throw new RuntimeException('IMAP SELECT INBOX failed.');
        }
    }

    public function fetchInboxSince($socket, ?\DateTimeInterface $since): array
    {
        $this->selectInbox($socket);

        $criteria = $since instanceof \DateTimeInterface
            ? 'SINCE '.$since->format('d-M-Y')
            : 'ALL';

        $tagSearch = 'A003';
        $this->write($socket, "{$tagSearch} UID SEARCH {$criteria}");
        try {
            $searchResponse = $this->readUntilTagged($socket, $tagSearch);
        } catch (RuntimeException $exception) {
            throw new RuntimeException('IMAP SEARCH read failed: '.$exception->getMessage(), 0, $exception);
        }

        if (! preg_match('/\* SEARCH(.*)$/im', $searchResponse, $matches)) {
            return [];
        }

        $uids = array_values(array_filter(array_map(
            static fn (string $part): string => trim($part),
            preg_split('/\s+/', trim($matches[1])) ?: [],
        ), static fn (string $part): bool => $part !== '' && ctype_digit($part)));

        // Newest first — oldest-first often hit huge legacy MIME and timed out mid-read.
        $uids = array_reverse($uids);
        $messages = [];

        foreach ($uids as $index => $uid) {
            // Cap per-sync volume for first-pass reliability on free GMX accounts.
            if ($index >= 25) {
                break;
            }

            $tag = sprintf('A%03d', 100 + $index);

            try {
                $parsed = $this->fetchOneMessage($socket, $uid, $tag);
            } catch (RuntimeException $exception) {
                // Socket likely dead or desynced — return what we already parsed instead of failing the sync.
                Log::warning('gmx.imap.fetch.aborted', [
                    'uid' => $uid,
                    'fetched_so_far' => count($messages),
                    'error' => $exception->getMessage(),
                ]);

                break;
            }

            if ($parsed !== null) {
                $messages[] = $parsed;
            }
        }

        return $messages;
    }

    /**
     * @param  resource  $socket
     */
    public function logout($socket): void
    {
        try {
            $this->write($socket, 'A999 LOGOUT');
            $this->readUntilTagged($socket, 'A999');
        } catch (\Throwable) {
            // ignore logout failures
        }

        fclose($socket);
    }

    /**
     * Resolve an IMAP UID for a stored provider_message_id (Message-ID header or imap-uid-N fallback).
     *
     * @param  resource  $socket
     */
    public function resolveUidForProviderId($socket, string $providerMessageId): ?string
    {
        if (preg_match('/^imap-uid-(\d+)$/i', $providerMessageId, $matches)) {
            return $matches[1];
        }

        $candidates = array_values(array_unique(array_filter([
            trim($providerMessageId),
            trim($providerMessageId, " \t<>"),
            '<'.trim($providerMessageId, " \t<>").'>',
        ])));

        foreach ($candidates as $index => $candidate) {
            $searchTag = 'ZSR'.sprintf('%02d', $index);
            $this->write($socket, "{$searchTag} UID SEARCH HEADER Message-ID ".$this->quote($candidate));
            $response = $this->readUntilTagged($socket, $searchTag);

            if (preg_match('/\* SEARCH\s+(\d+(?:\s+\d+)*)/i', $response, $matches)) {
                $uids = preg_split('/\s+/', trim($matches[1])) ?: [];
                $first = $uids[0] ?? '';

                return $first !== '' && ctype_digit($first) ? $first : null;
            }
        }

        return null;
    }

    /**
     * Fetch file attachments (PDF etc.) for one message UID. INBOX must be selected.
     *
     * @param  resource  $socket
     * @return list<array{section:string,filename:string,mime:string,contents:string}>
     */
    public function fetchAttachmentParts($socket, string $uid): array
    {
        $tag = 'ZBS1';
        $this->write($socket, "{$tag} UID FETCH {$uid} (BODYSTRUCTURE)");
        $meta = $this->readUntilTagged($socket, $tag);

        if (! str_contains(strtoupper($meta), "{$tag} OK")) {
            return [];
        }

        $plan = $this->planPartsFromBodystructure($meta);
        if ($plan['attachments'] === []) {
            return [];
        }

        $items = [];
        foreach ($plan['attachments'] as $attachment) {
            $limit = min(max((int) $attachment['size'] + 8192, 1), 5_500_000);
            $items[] = 'BODY.PEEK['.$attachment['section'].']<0.'.$limit.'>';
        }

        $tagBody = 'ZBD1';
        $this->write($socket, $tagBody.' UID FETCH '.$uid.' ('.implode(' ', $items).')');
        $bodyFetch = $this->readUntilTagged($socket, $tagBody);

        if (! str_contains(strtoupper($bodyFetch), "{$tagBody} OK")) {
            return [];
        }

        return $this->collectAttachments($bodyFetch, $plan);
    }

    /**
     * @param  resource  $socket
     */
    private function write($socket, string $command): void
    {
        $written = fwrite($socket, $command."\r\n");

        if ($written === false) {
            throw new RuntimeException('IMAP write failed.');
        }
    }

    /**
     * @param  resource  $socket
     */
    private function readLine($socket): string
    {
        $line = @fgets($socket);

        if ($line === false) {
            $meta = @stream_get_meta_data($socket);
            $timedOut = is_array($meta) && ($meta['timed_out'] ?? false);
            throw new RuntimeException($timedOut ? 'IMAP read timed out.' : 'IMAP read failed.');
        }

        return rtrim($line, "\r\n");
    }

    /**
     * @param  resource  $socket
     */
    private function readBytes($socket, int $length): string
    {
        $buffer = '';

        while (strlen($buffer) < $length) {
            $chunk = fread($socket, $length - strlen($buffer));

            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('IMAP literal read failed.');
            }

            $buffer .= $chunk;
        }

        return $buffer;
    }

    /**
     * Read until the tagged completion line, correctly consuming IMAP literals.
     *
     * @param  resource  $socket
     */
    private function readUntilTagged($socket, string $tag): string
    {
        $buffer = '';

        while (true) {
            $line = $this->readLine($socket);

            if (preg_match('/\{(\d+)\}$/', $line, $matches)) {
                $length = (int) $matches[1];
                $literal = $this->readBytes($socket, $length);
                $buffer .= $line."\n".$literal;

                // IMAP literals are followed by CRLF before the next line.
                continue;
            }

            $buffer .= $line."\n";

            if (str_starts_with($line, $tag.' ')) {
                return $buffer;
            }
        }
    }

    private function quote(string $value): string
    {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }

    /**
     * @param  resource  $socket
     * @return array{
     *     provider_message_id: string,
     *     from_address: string,
     *     to_address: string,
     *     subject: string,
     *     body_text: string|null,
     *     body_html: string|null,
     *     received_at: string|null
     * }|null
     */
    private function fetchOneMessage($socket, string $uid, string $tag): ?array
    {
        // Step 1: headers + BODYSTRUCTURE so we pick text/html and skip PDF attachments.
        $this->write(
            $socket,
            "{$tag} UID FETCH {$uid} (BODY.PEEK[HEADER.FIELDS (FROM TO SUBJECT DATE MESSAGE-ID)] BODYSTRUCTURE)",
        );
        $meta = $this->readUntilTagged($socket, $tag);

        if (! str_contains(strtoupper($meta), "{$tag} OK")) {
            return null;
        }

        $plan = $this->planPartsFromBodystructure($meta);
        $items = [];

        if ($plan['plain_section'] !== null) {
            $items[] = 'BODY.PEEK['.$plan['plain_section'].']<0.32767>';
        }
        if ($plan['html_section'] !== null) {
            $items[] = 'BODY.PEEK['.$plan['html_section'].']<0.49151>';
        }
        foreach ($plan['images'] as $image) {
            // Fetch full encoded part when possible (base64 expands ~4/3); cap socket read.
            $limit = min(max((int) $image['size'] + 4096, 1), 400_000);
            $items[] = 'BODY.PEEK['.$image['section'].']<0.'.$limit.'>';
        }
        foreach ($plan['attachments'] as $attachment) {
            $limit = min(max((int) $attachment['size'] + 8192, 1), 5_500_000);
            $items[] = 'BODY.PEEK['.$attachment['section'].']<0.'.$limit.'>';
        }

        // Fallback when structure parse fails: classic part 1/2 + MIME headers.
        if ($items === []) {
            $items = [
                'BODY.PEEK[1.MIME]',
                'BODY.PEEK[2.MIME]',
                'BODY.PEEK[1]<0.16383>',
                'BODY.PEEK[2]<0.16383>',
            ];
        }

        $tagBody = $tag.'B';
        $this->write($socket, $tagBody.' UID FETCH '.$uid.' ('.implode(' ', $items).')');
        $bodyFetch = $this->readUntilTagged($socket, $tagBody);

        if (! str_contains(strtoupper($bodyFetch), "{$tagBody} OK")) {
            return $this->parseFetch($meta, $uid);
        }

        $assembled = $this->assembleMessage($meta, $bodyFetch, $uid, $plan);
        if ($assembled === null) {
            return null;
        }

        $assembled['attachments'] = $this->collectAttachments($bodyFetch, $plan);

        return $assembled;
    }

    /**
     * @return array{
     *     plain_section: ?string,
     *     html_section: ?string,
     *     plain_meta: ?array{encoding:?string,charset:?string},
     *     html_meta: ?array{encoding:?string,charset:?string},
     *     images: list<array{section:string,content_id:string,subtype:string,encoding:?string,size:int}>,
     *     attachments: list<array{section:string,type:string,subtype:string,encoding:?string,size:int,name:?string}>
     * }
     */
    private function planPartsFromBodystructure(string $fetch): array
    {
        $empty = [
            'plain_section' => null,
            'html_section' => null,
            'plain_meta' => null,
            'html_meta' => null,
            'images' => [],
            'attachments' => [],
        ];

        if (! preg_match('/BODYSTRUCTURE\s+/i', $fetch, $m, PREG_OFFSET_CAPTURE)) {
            return $empty;
        }

        $start = $m[0][1] + strlen($m[0][0]);
        [$tree] = $this->parseImapList(substr($fetch, $start));
        if (! is_array($tree)) {
            return $empty;
        }

        $leaves = [];
        $this->walkBodyStructure($tree, '', $leaves);

        $plain = null;
        $html = null;
        $images = [];
        $attachments = [];

        foreach ($leaves as $leaf) {
            $type = strtolower($leaf['type']);
            $subtype = strtolower($leaf['subtype']);

            if ($type === 'text' && $subtype === 'plain' && $plain === null) {
                $plain = $leaf;
            } elseif ($type === 'text' && $subtype === 'html' && $html === null) {
                $html = $leaf;
            } elseif (
                $type === 'image'
                && $leaf['content_id'] !== null
                && $leaf['content_id'] !== ''
                && count($images) < 12
                && $leaf['size'] <= 350_000
            ) {
                $images[] = [
                    'section' => $leaf['section'],
                    'content_id' => $leaf['content_id'],
                    'subtype' => $subtype !== '' ? $subtype : 'png',
                    'encoding' => $leaf['encoding'],
                    'size' => $leaf['size'],
                ];
            } elseif ($this->leafIsFileAttachment($leaf) && count($attachments) < 8) {
                $attachments[] = [
                    'section' => $leaf['section'],
                    'type' => $type,
                    'subtype' => $subtype !== '' ? $subtype : 'octet-stream',
                    'encoding' => $leaf['encoding'],
                    'size' => $leaf['size'],
                    'name' => $leaf['name'],
                ];
            }
        }

        return [
            'plain_section' => $plain['section'] ?? null,
            'html_section' => $html['section'] ?? null,
            'plain_meta' => $plain === null ? null : [
                'encoding' => $plain['encoding'],
                'charset' => $plain['charset'],
            ],
            'html_meta' => $html === null ? null : [
                'encoding' => $html['encoding'],
                'charset' => $html['charset'],
            ],
            'images' => $images,
            'attachments' => $attachments,
        ];
    }

    /**
     * @param  array{section:string,type:string,subtype:string,encoding:?string,charset:?string,content_id:?string,size:int,name:?string}  $leaf
     */
    private function leafIsFileAttachment(array $leaf): bool
    {
        $type = strtolower($leaf['type']);
        $subtype = strtolower($leaf['subtype']);
        $size = (int) $leaf['size'];

        if ($size <= 0 || $size > 5_000_000) {
            return false;
        }

        if ($type === 'text' && in_array($subtype, ['plain', 'html'], true)) {
            return false;
        }

        if ($type === 'image' && $leaf['content_id'] !== null && $leaf['content_id'] !== '') {
            return false;
        }

        if ($type === 'multipart') {
            return false;
        }

        return true;
    }

    /**
     * @param  array{
     *     attachments: list<array{section:string,type:string,subtype:string,encoding:?string,size:int,name:?string}>
     * }  $plan
     * @return list<array{section:string,filename:string,mime:string,contents:string}>
     */
    private function collectAttachments(string $bodyFetch, array $plan): array
    {
        $out = [];

        foreach ($plan['attachments'] as $attachment) {
            $raw = $this->extractBodySectionRaw($bodyFetch, $attachment['section']);
            if ($raw === null || $raw === '') {
                continue;
            }

            $mimeType = strtolower($attachment['type'].'/'.$attachment['subtype']);
            $mime = $this->syntheticMimeHeaders($mimeType, null, $attachment['encoding']);
            $bytes = $this->decodeTransferBinary($raw, $mime);
            if ($bytes === '') {
                continue;
            }

            $filename = $attachment['name'] ?? ('attachment-'.$attachment['section']);
            $filename = $this->decodeMimeHeader((string) $filename);
            if ($filename === '') {
                $filename = 'attachment-'.$attachment['section'];
            }

            $out[] = [
                'section' => $attachment['section'],
                'filename' => $filename,
                'mime' => $mimeType,
                'contents' => $bytes,
            ];
        }

        return $out;
    }

    /**
     * @param  mixed  $node
     * @param  list<array{section:string,type:string,subtype:string,encoding:?string,charset:?string,content_id:?string,size:int,name:?string}>  $out
     */
    private function walkBodyStructure(mixed $node, string $prefix, array &$out): void
    {
        if (! is_array($node) || $node === []) {
            return;
        }

        // Multipart: ((part)(part)...) "MIXED" ...
        if (isset($node[0]) && is_array($node[0])) {
            $index = 1;
            foreach ($node as $child) {
                if (! is_array($child)) {
                    break;
                }
                $section = $prefix === '' ? (string) $index : $prefix.'.'.$index;
                $this->walkBodyStructure($child, $section, $out);
                $index++;
            }

            return;
        }

        // Leaf: "TEXT" "PLAIN" ("CHARSET" "UTF-8") NIL NIL "QUOTED-PRINTABLE" 123 ...
        if (! is_string($node[0] ?? null) || ! is_string($node[1] ?? null)) {
            return;
        }

        $section = $prefix === '' ? '1' : $prefix;
        $params = is_array($node[2] ?? null) ? $node[2] : [];
        $charset = null;
        $name = null;
        for ($i = 0; $i + 1 < count($params); $i += 2) {
            if (! is_string($params[$i]) || ! is_string($params[$i + 1])) {
                continue;
            }
            if (strcasecmp($params[$i], 'CHARSET') === 0) {
                $charset = $params[$i + 1];
            } elseif (strcasecmp($params[$i], 'NAME') === 0) {
                $name = $params[$i + 1];
            }
        }

        $contentId = is_string($node[3] ?? null) ? trim($node[3], " \t<>") : null;
        $encoding = is_string($node[5] ?? null) ? strtolower($node[5]) : null;
        $size = is_numeric($node[6] ?? null) ? (int) $node[6] : 0;

        $out[] = [
            'section' => $section,
            'type' => (string) $node[0],
            'subtype' => (string) $node[1],
            'encoding' => $encoding,
            'charset' => $charset,
            'content_id' => $contentId !== '' ? $contentId : null,
            'size' => $size,
            'name' => $name !== '' ? $name : null,
        ];
    }

    /**
     * Parse one IMAP "list" / atom starting at offset 0.
     *
     * @return array{0:mixed,1:int}
     */
    private function parseImapList(string $input): array
    {
        $input = ltrim($input);
        if ($input === '') {
            return [null, 0];
        }

        if ($input[0] === '(') {
            $pos = 1;
            $items = [];
            $len = strlen($input);
            while ($pos < $len) {
                while ($pos < $len && ctype_space($input[$pos])) {
                    $pos++;
                }
                if ($pos < $len && $input[$pos] === ')') {
                    return [$items, $pos + 1];
                }
                [$value, $consumed] = $this->parseImapList(substr($input, $pos));
                $items[] = $value;
                $pos += max(1, $consumed);
            }

            return [$items, $pos];
        }

        if ($input[0] === '"') {
            $pos = 1;
            $buf = '';
            $len = strlen($input);
            while ($pos < $len) {
                $ch = $input[$pos];
                if ($ch === '\\' && $pos + 1 < $len) {
                    $buf .= $input[$pos + 1];
                    $pos += 2;
                    continue;
                }
                if ($ch === '"') {
                    return [$buf, $pos + 1];
                }
                $buf .= $ch;
                $pos++;
            }

            return [$buf, $pos];
        }

        if (preg_match('/^(NIL)(?=[\s)]|$)/i', $input, $m)) {
            return [null, strlen($m[1])];
        }

        if (preg_match('/^([^\s()]+)/', $input, $m)) {
            $atom = $m[1];
            if (is_numeric($atom)) {
                return [str_contains($atom, '.') ? (float) $atom : (int) $atom, strlen($atom)];
            }

            return [$atom, strlen($atom)];
        }

        return [null, 1];
    }

    /**
     * @param  array{
     *     plain_section: ?string,
     *     html_section: ?string,
     *     plain_meta: ?array{encoding:?string,charset:?string},
     *     html_meta: ?array{encoding:?string,charset:?string},
     *     images: list<array{section:string,content_id:string,subtype:string,encoding:?string,size:int}>
     * }  $plan
     * @return array{
     *     provider_message_id: string,
     *     from_address: string,
     *     to_address: string,
     *     subject: string,
     *     body_text: string|null,
     *     body_html: string|null,
     *     received_at: string|null
     * }|null
     */
    private function assembleMessage(string $metaFetch, string $bodyFetch, string $fallbackId, array $plan): ?array
    {
        $from = $this->headerValue($metaFetch, 'From') ?? '';
        $to = $this->headerValue($metaFetch, 'To') ?? '';
        $subject = $this->decodeMimeHeader($this->headerValue($metaFetch, 'Subject') ?? '');
        $date = $this->headerValue($metaFetch, 'Date');
        $messageId = $this->headerValue($metaFetch, 'Message-ID') ?? $this->headerValue($metaFetch, 'Message-Id');

        $bodyText = null;
        $bodyHtml = null;

        if ($plan['plain_section'] !== null) {
            $raw = $this->extractBodySectionRaw($bodyFetch, $plan['plain_section']);
            if ($raw !== null) {
                $mime = $this->syntheticMimeHeaders('text/plain', $plan['plain_meta']['charset'] ?? null, $plan['plain_meta']['encoding'] ?? null);
                $bodyText = $this->normalizePlainBody($raw, $mime);
            }
        }

        if ($plan['html_section'] !== null) {
            $raw = $this->extractBodySectionRaw($bodyFetch, $plan['html_section']);
            if ($raw !== null) {
                $mime = $this->syntheticMimeHeaders('text/html', $plan['html_meta']['charset'] ?? null, $plan['html_meta']['encoding'] ?? null);
                $bodyHtml = $this->normalizeHtmlBody($raw, $mime);
            }
        }

        // Fallback parse when structure plan was empty / incomplete.
        if ($bodyText === null && $bodyHtml === null) {
            return $this->parseFetch($metaFetch."\n".$bodyFetch, $fallbackId);
        }

        if ($bodyHtml !== null && $plan['images'] !== []) {
            $cidMap = [];
            foreach ($plan['images'] as $image) {
                $raw = $this->extractBodySectionRaw($bodyFetch, $image['section']);
                if ($raw === null || $raw === '') {
                    continue;
                }
                $mime = $this->syntheticMimeHeaders('image/'.$image['subtype'], null, $image['encoding']);
                $bytes = $this->decodeTransferBinary($raw, $mime);
                if ($bytes === '' || ! $this->looksLikeImageBytes($bytes)) {
                    continue;
                }
                $subtype = preg_replace('/[^a-z0-9.+-]/i', '', $image['subtype']) ?: 'png';
                if (str_starts_with($bytes, "\x89PNG")) {
                    $subtype = 'png';
                } elseif (str_starts_with($bytes, "\xff\xd8\xff")) {
                    $subtype = 'jpeg';
                } elseif (str_starts_with($bytes, 'GIF8')) {
                    $subtype = 'gif';
                }
                $cidMap[$this->normalizeCid($image['content_id'])] = 'data:image/'.strtolower($subtype).';base64,'.base64_encode($bytes);
            }
            if ($cidMap !== []) {
                $bodyHtml = $this->rewriteCidImages($bodyHtml, $cidMap);
            }
        }

        // After inlining images, allow a larger HTML body (mediumText) but still cap.
        if ($bodyHtml !== null && strlen($bodyHtml) > 900_000) {
            $bodyHtml = substr($bodyHtml, 0, 900_000)."\n…[truncated]";
        }

        $bodyText = $this->ensurePlainText($bodyText, $bodyHtml);

        return $this->finalizeMessageRow($from, $to, $subject, $date, $messageId, $fallbackId, $bodyText, $bodyHtml);
    }

    private function syntheticMimeHeaders(string $contentType, ?string $charset, ?string $encoding): string
    {
        $headers = 'Content-Type: '.$contentType;
        if ($charset !== null && $charset !== '') {
            $headers .= '; charset='.$charset;
        }
        $headers .= "\r\n";
        if ($encoding !== null && $encoding !== '') {
            $headers .= 'Content-Transfer-Encoding: '.$encoding."\r\n";
        }

        return $headers;
    }

    private function normalizeCid(string $contentId): string
    {
        return strtolower(trim($contentId, " \t<>\"'"));
    }

    /**
     * @param  array<string, string>  $cidMap
     */
    private function rewriteCidImages(string $html, array $cidMap): string
    {
        return (string) preg_replace_callback(
            '/(src\s*=\s*)([\'"])cid:([^\'"]+)\2/i',
            function (array $m) use ($cidMap): string {
                $key = $this->normalizeCid($m[3]);
                if (! isset($cidMap[$key])) {
                    return $m[0];
                }

                return $m[1].$m[2].$cidMap[$key].$m[2];
            },
            $html,
        );
    }

    /**
     * Decode a binary MIME part (images/PDFs). Never run charset/UTF-8 conversion —
     * that corrupts PNG/JPEG bytes and produces broken data: URIs.
     */
    private function decodeTransferBinary(string $body, ?string $mimeHeaders = null): string
    {
        $hasInlineHeaders = preg_match('/Content-(?:Type|Transfer-Encoding):/i', $body) === 1;
        $headerSource = $hasInlineHeaders ? $body : ($mimeHeaders ?? '');

        $encoding = null;
        if ($headerSource !== '' && preg_match('/Content-Transfer-Encoding:\s*([^\s;]+)/i', $headerSource, $matches)) {
            $encoding = strtolower(trim($matches[1], " \t\"'"));
        }

        if ($hasInlineHeaders && preg_match('/\r?\n\r?\n(.*)\z/s', $body, $parts)) {
            $payload = $parts[1];
        } else {
            $payload = $body;
        }

        return match ($encoding) {
            'base64' => base64_decode(preg_replace('/\s+/', '', $payload) ?? '', true) ?: '',
            'quoted-printable' => quoted_printable_decode($payload),
            default => $payload,
        };
    }

    private function ensurePlainText(?string $bodyText, ?string $bodyHtml): ?string
    {
        if ($bodyText !== null && $bodyText !== '' && $bodyText !== '[multipart body omitted]' && $bodyText !== '[attachment omitted]') {
            if (preg_match('/<(?:html|body|p|div|meta|br|table)\b/i', $bodyText)) {
                return trim(html_entity_decode(strip_tags($bodyText), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }

            return $bodyText;
        }

        if ($bodyHtml !== null && $bodyHtml !== '') {
            return trim(html_entity_decode(strip_tags($bodyHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return $bodyText;
    }

    /**
     * @return array{
     *     provider_message_id: string,
     *     from_address: string,
     *     to_address: string,
     *     subject: string,
     *     body_text: string|null,
     *     body_html: string|null,
     *     received_at: string|null
     * }|null
     */
    private function parseFetch(string $fetch, string $fallbackId): ?array
    {
        $from = $this->headerValue($fetch, 'From') ?? '';
        $to = $this->headerValue($fetch, 'To') ?? '';
        $subject = $this->decodeMimeHeader($this->headerValue($fetch, 'Subject') ?? '');
        $date = $this->headerValue($fetch, 'Date');
        $messageId = $this->headerValue($fetch, 'Message-ID') ?? $this->headerValue($fetch, 'Message-Id');

        $part1 = $this->extractBodySectionRaw($fetch, '1') ?? $this->extractBodySectionRaw($fetch, 'TEXT');
        $part2 = $this->extractBodySectionRaw($fetch, '2');
        $mime1 = $this->extractBodySectionRaw($fetch, '1.MIME');
        $mime2 = $this->extractBodySectionRaw($fetch, '2.MIME');

        $bodyText = null;
        if ($part1 !== null && ! $this->mimeLooksLikeAttachment($mime1)) {
            $bodyText = $this->normalizePlainBody($part1, $mime1);
        }

        $bodyHtml = null;
        foreach ([$part2, $part1] as $candidate) {
            if ($candidate === null) {
                continue;
            }
            $mime = $candidate === $part2 ? $mime2 : $mime1;
            if ($this->mimeLooksLikeAttachment($mime)) {
                continue;
            }
            $html = $this->normalizeHtmlBody($candidate, $mime);
            if ($html !== null) {
                $bodyHtml = $html;
                break;
            }
        }

        $bodyText = $this->ensurePlainText($bodyText, $bodyHtml);

        return $this->finalizeMessageRow($from, $to, $subject, $date, $messageId, $fallbackId, $bodyText, $bodyHtml);
    }

    private function mimeLooksLikeAttachment(?string $mimeHeaders): bool
    {
        if ($mimeHeaders === null || $mimeHeaders === '') {
            return false;
        }

        return (bool) preg_match('/Content-Type:\s*(application|image|audio|video)\//i', $mimeHeaders);
    }

    /**
     * @return array{
     *     provider_message_id: string,
     *     from_address: string,
     *     to_address: string,
     *     subject: string,
     *     body_text: string|null,
     *     body_html: string|null,
     *     received_at: string|null
     * }|null
     */
    private function finalizeMessageRow(
        string $from,
        string $to,
        string $subject,
        ?string $date,
        ?string $messageId,
        string $fallbackId,
        ?string $bodyText,
        ?string $bodyHtml,
    ): ?array {
        $receivedAt = null;
        if (is_string($date) && $date !== '') {
            try {
                $receivedAt = (new \DateTimeImmutable($date))->format(\DateTimeInterface::ATOM);
            } catch (\Throwable) {
                $receivedAt = null;
            }
        }

        if ($receivedAt === null) {
            $receivedAt = (new \DateTimeImmutable('now'))->format(\DateTimeInterface::ATOM);
        }

        $providerId = is_string($messageId) && trim($messageId) !== ''
            ? trim($messageId)
            : 'imap-uid-'.$fallbackId;

        $fromAddress = $this->extractEmail($from) ?: $from;
        $toAddress = $this->extractEmail($to) ?: $to;

        if ($fromAddress === '' && $toAddress === '' && $subject === '' && ($bodyText === null || $bodyText === '')) {
            return null;
        }

        return [
            'provider_message_id' => $providerId,
            'from_address' => $fromAddress !== '' ? $fromAddress : 'unknown@gmx.local',
            'to_address' => $toAddress,
            'subject' => $subject,
            'body_text' => $bodyText,
            'body_html' => $bodyHtml,
            'received_at' => $receivedAt,
            'attachments' => [],
        ];
    }

    private function extractBodySectionRaw(string $fetch, string $section): ?string
    {
        // Partial fetches reply as BODY[1]<0> {n}; full fetches as BODY[1] {n}.
        $pattern = 'BODY\['.preg_quote($section, '/').'\](?:<\d+>)?';

        if (preg_match('/'.$pattern.'\s*\{(\d+)\}\n/s', $fetch, $matches, PREG_OFFSET_CAPTURE)) {
            $length = (int) $matches[1][0];
            $start = $matches[0][1] + strlen($matches[0][0]);
            $body = substr($fetch, $start, $length);

            return $body === false || $body === '' ? null : $body;
        }

        if (preg_match('/'.$pattern.'\s+"((?:\\\\.|[^"\\\\])*)"/s', $fetch, $matches)) {
            return stripcslashes($matches[1]);
        }

        if (preg_match('/'.$pattern.'\s+NIL/i', $fetch)) {
            return null;
        }

        return null;
    }

    private function normalizePlainBody(string $body, ?string $mimeHeaders = null): string
    {
        $body = str_replace("\0", '', $body);
        $peeled = $this->extractMimePart($body, 'text/plain');
        $partMime = null;

        if ($peeled !== null) {
            $partMime = $peeled;
            $body = $peeled;
        } else {
            $body = $this->extractPlainTextFromMime($body);
        }

        $decoded = $this->decodeTransfer($body, $partMime ?? $mimeHeaders);

        // Strip leftover base64/PDF blobs that slipped through multipart peel.
        if (preg_match('/^%PDF-/m', $decoded) || preg_match('/^JVBERi0/m', $decoded)) {
            $decoded = '[attachment omitted]';
        }

        if (strlen($decoded) > 80_000) {
            $decoded = substr($decoded, 0, 80_000)."\n…[truncated]";
        }

        return trim($decoded);
    }

    private function normalizeHtmlBody(string $body, ?string $mimeHeaders = null): ?string
    {
        $body = str_replace("\0", '', $body);
        if ($this->mimeLooksLikeAttachment($mimeHeaders)) {
            return null;
        }

        $htmlPart = $this->extractMimePart($body, 'text/html');
        $partMime = $htmlPart;

        if ($htmlPart === null) {
            // Bare HTML part (no inline MIME headers) — accept if decoded payload looks like markup.
            $probe = $this->decodeTransfer($body, $mimeHeaders);
            if ($this->looksLikeBinaryOrPdf($probe)) {
                return null;
            }
            if (! preg_match('/<(?:html|body|div|p|a|table|br|span)\b/i', $probe)) {
                return null;
            }
            // Reject if this is clearly plain text that happens to mention a tag word.
            $headerProbe = $mimeHeaders ?? $body;
            if (preg_match('/Content-Type:\s*text\/plain/i', $headerProbe)) {
                return null;
            }
            // Binary PDF can randomly match <p/<div — require a real HTML ratio.
            if (! $this->looksLikeHtmlDocument($probe)) {
                return null;
            }
            $htmlPart = $body;
            $partMime = $mimeHeaders;
        }

        $decoded = $this->decodeTransfer($htmlPart, $partMime);

        if ($this->looksLikeBinaryOrPdf($decoded) || ! $this->looksLikeHtmlDocument($decoded)) {
            return null;
        }

        // Keep room for later cid→data-uri expansion (raised again in assembleMessage/sync).
        if (strlen($decoded) > 200_000) {
            $decoded = substr($decoded, 0, 200_000)."\n…[truncated]";
        }

        return trim($decoded) !== '' ? trim($decoded) : null;
    }

    private function looksLikeBinaryOrPdf(string $value): bool
    {
        $trim = ltrim($value);

        return str_starts_with($trim, '%PDF')
            || str_starts_with($trim, 'JVBERi0')
            || preg_match('/^%PDF-/m', $value) === 1;
    }

    private function looksLikeImageBytes(string $bytes): bool
    {
        return str_starts_with($bytes, "\x89PNG")
            || str_starts_with($bytes, "\xff\xd8\xff")
            || str_starts_with($bytes, 'GIF8')
            || str_starts_with($bytes, 'RIFF');
    }

    private function looksLikeHtmlDocument(string $value): bool
    {
        if (! preg_match('/<(?:html|body|div|p|a|table|br|span|meta)\b/i', $value)) {
            return false;
        }

        // PDF/binary streams can coincidentally contain "<p" etc. Require tag density.
        $len = max(strlen($value), 1);
        $tagMatches = preg_match_all('/<[a-zA-Z][^>]*>/', $value) ?: 0;
        if ($tagMatches >= 2) {
            return true;
        }

        // Short real HTML snippets (one <p>...) are fine if mostly printable.
        $printable = preg_match_all('/[\x09\x0A\x0D\x20-\x7E\xC2-\xF4]/', substr($value, 0, 4000)) ?: 0;
        $sample = min($len, 4000);

        return ($printable / $sample) > 0.85;
    }

    private function decodeTransfer(string $body, ?string $mimeHeaders = null): string
    {
        $hasInlineHeaders = preg_match('/Content-(?:Type|Transfer-Encoding):/i', $body) === 1;
        $headerSource = $hasInlineHeaders ? $body : ($mimeHeaders ?? '');

        $encoding = null;
        if ($headerSource !== '' && preg_match('/Content-Transfer-Encoding:\s*([^\s;]+)/i', $headerSource, $matches)) {
            $encoding = strtolower(trim($matches[1], " \t\"'"));
        }

        // Drop MIME headers if present so only the payload remains.
        if ($hasInlineHeaders && preg_match('/\r?\n\r?\n(.*)\z/s', $body, $parts)) {
            $payload = $parts[1];
        } else {
            $payload = $body;
        }

        // Only decode when CTE is explicit. Default QP scrambled 8bit/base64 leaf parts.
        $decoded = match ($encoding) {
            'base64' => base64_decode(preg_replace('/\s+/', '', $payload) ?? '', true) ?: $payload,
            'quoted-printable' => quoted_printable_decode($payload),
            default => $payload,
        };

        $decoded = str_replace("\r\n", "\n", $decoded);
        $charset = $this->extractCharset($headerSource);

        if ($charset !== null && ! in_array($charset, ['utf-8', 'utf8', 'us-ascii', 'ascii'], true)) {
            $from = match ($charset) {
                'iso-8859-1', 'latin1', 'latin-1' => 'ISO-8859-1',
                'windows-1252', 'cp1252' => 'Windows-1252',
                default => $charset,
            };
            $converted = @mb_convert_encoding($decoded, 'UTF-8', $from);
            if (is_string($converted) && $converted !== '') {
                $decoded = $converted;
            }
        } elseif (! mb_check_encoding($decoded, 'UTF-8')) {
            $converted = @mb_convert_encoding($decoded, 'UTF-8', 'UTF-8, ISO-8859-1, Windows-1252');
            $decoded = is_string($converted) ? $converted : preg_replace('/[^\x09\x0A\x0D\x20-\x7E]/', '?', $decoded) ?? '';
        }

        return $decoded;
    }

    private function extractCharset(string $headers): ?string
    {
        if ($headers === '') {
            return null;
        }

        if (preg_match('/charset\s*=\s*"?([^";\s]+)"?/i', $headers, $matches)) {
            return strtolower(trim($matches[1], " \t\"'"));
        }

        return null;
    }

    private function extractMimePart(string $raw, string $contentType): ?string
    {
        if (! str_contains($raw, 'Content-Type:')) {
            return null;
        }

        $type = preg_quote($contentType, '/');
        // Return headers + body so decodeTransfer can read Content-Transfer-Encoding.
        if (preg_match(
            '/(Content-Type:\s*'.$type.'[^\n]*\n(?:[^\n]+:[^\n]*\n)*\s*\n.*?)(?=\n------=|\n--[A-Za-z0-9_\/=+-]+|\n--|_Part_|\z)/is',
            $raw,
            $matches,
        )) {
            return trim($matches[1]);
        }

        return null;
    }

    private function extractPlainTextFromMime(string $raw): string
    {
        if (! str_contains($raw, 'Content-Type:') && ! str_contains($raw, '------=')) {
            return $raw;
        }

        $plain = $this->extractMimePart($raw, 'text/plain');
        if ($plain !== null) {
            return $plain;
        }

        // Multipart with no clearly marked text/plain — keep a short head only.
        if (str_starts_with(ltrim($raw), '------=') || str_contains($raw, 'Content-Transfer-Encoding: base64')) {
            return '[multipart body omitted]';
        }

        return $raw;
    }

    private function headerValue(string $raw, string $name): ?string
    {
        $pattern = '/^'.preg_quote($name, '/').':\s*(.+)$/mi';

        if (! preg_match($pattern, $raw, $matches)) {
            return null;
        }

        return trim($matches[1]);
    }

    private function decodeMimeHeader(string $value): string
    {
        if ($value === '' || ! function_exists('iconv_mime_decode')) {
            return $value;
        }

        $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

        return is_string($decoded) && $decoded !== '' ? $decoded : $value;
    }

    private function extractEmail(string $value): string
    {
        if (preg_match('/<([^>]+)>/', $value, $matches)) {
            return strtolower(trim($matches[1]));
        }

        return strtolower(trim($value));
    }
}
