<?php

namespace Tests\Unit;

use App\Services\Gmx\MinimalImapClient;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class MinimalImapClientMimeTest extends TestCase
{
    public function test_quoted_printable_iso8859_1_plain_via_mime_headers(): void
    {
        // "Grüße für die Ausbildung" in ISO-8859-1 as quoted-printable.
        $payload = "Gr=FC=DFe f=FCr die Ausbildung";
        $mime1 = "Content-Type: text/plain; charset=iso-8859-1\r\nContent-Transfer-Encoding: quoted-printable\r\n";

        $parsed = $this->parseFetch($this->buildFetch(
            from: 'fortbildung@apm.de',
            subject: 'Bewerbung',
            part1: $payload,
            mime1: $mime1,
        ));

        $this->assertNotNull($parsed);
        $this->assertStringContainsString('Grüße', (string) $parsed['body_text']);
        $this->assertStringContainsString('für', (string) $parsed['body_text']);
        $this->assertStringContainsString('Ausbildung', (string) $parsed['body_text']);
        $this->assertStringNotContainsString('=FC', (string) $parsed['body_text']);
    }

    public function test_base64_utf8_html_via_mime_headers(): void
    {
        $html = '<html><body><p>Vielen Dank für Ihre Bewerbung bei APM.</p></body></html>';
        $payload = chunk_split(base64_encode($html), 76, "\r\n");
        $mime2 = "Content-Type: text/html; charset=\"utf-8\"\r\nContent-Transfer-Encoding: base64\r\n";
        $mime1 = "Content-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: 8bit\r\n";

        $parsed = $this->parseFetch($this->buildFetch(
            from: 'fortbildung@apm.de',
            subject: 'Eingangsbestätigung',
            part1: 'Vielen Dank für Ihre Bewerbung bei APM.',
            mime1: $mime1,
            part2: $payload,
            mime2: $mime2,
        ));

        $this->assertNotNull($parsed);
        $this->assertStringContainsString('Vielen Dank', (string) $parsed['body_text']);
        $this->assertNotNull($parsed['body_html']);
        $this->assertStringContainsString('Bewerbung bei APM', (string) $parsed['body_html']);
        $this->assertStringNotContainsString(base64_encode('<html'), (string) $parsed['body_html']);
    }

    public function test_eightbit_utf8_without_cte_stays_readable(): void
    {
        $payload = "Hallo, schöne Grüße aus München.";
        $mime1 = "Content-Type: text/plain; charset=utf-8\r\n";

        $parsed = $this->parseFetch($this->buildFetch(
            from: 'hr@example.de',
            subject: '=?UTF-8?Q?Sch=C3=B6ne_Gr=C3=BC=C3=9Fe?=',
            part1: $payload,
            mime1: $mime1,
        ));

        $this->assertNotNull($parsed);
        $this->assertSame('Schöne Grüße', $parsed['subject']);
        $this->assertStringContainsString('schöne Grüße', (string) $parsed['body_text']);
        $this->assertStringContainsString('München', (string) $parsed['body_text']);
    }

    public function test_windows_1252_quoted_printable(): void
    {
        // Euro sign (0x80 in windows-1252) + German umlaut via QP.
        $payload = "Preis: =80 50 =96 bitte melden";
        $mime1 = "Content-Type: text/plain; charset=windows-1252\r\nContent-Transfer-Encoding: quoted-printable\r\n";

        $parsed = $this->parseFetch($this->buildFetch(
            from: 'office@example.de',
            subject: 'Preis',
            part1: $payload,
            mime1: $mime1,
        ));

        $this->assertNotNull($parsed);
        $this->assertStringContainsString('€', (string) $parsed['body_text']);
        $this->assertStringContainsString('bitte melden', (string) $parsed['body_text']);
        $this->assertStringNotContainsString('=80', (string) $parsed['body_text']);
    }

    public function test_pdf_attachment_is_not_treated_as_html(): void
    {
        $plain = "Sehr geehrte Frau Kouhgard,\n\nvielen Dank für Ihre Bewerbung.";
        $pdf = "%PDF-1.7\n4 0 obj\n<< /Filter /FlateDecode /Length 100 >>\nstream\nx\x9c<div><p>noise</p></div>\nendstream";
        $mime1 = "Content-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: 8bit\r\n";
        $mime2 = "Content-Type: application/pdf; name=\"info.pdf\"\r\nContent-Transfer-Encoding: base64\r\n";

        $parsed = $this->parseFetch($this->buildFetch(
            from: 'lilli.voormann@apm.de',
            subject: 'Informationen zum KompetenzCentrum Pflege',
            part1: $plain,
            mime1: $mime1,
            part2: $pdf,
            mime2: $mime2,
        ));

        $this->assertNotNull($parsed);
        $this->assertStringContainsString('Sehr geehrte Frau Kouhgard', (string) $parsed['body_text']);
        $this->assertNull($parsed['body_html']);
        $this->assertStringNotContainsString('%PDF', (string) $parsed['body_text']);
    }

    public function test_html_only_body_text_is_stripped_for_preview(): void
    {
        $html = '<meta charset="utf-8"><p>Guten Tag Mehrnaz Kouhgard,</p><p>hiermit bestätigen wir den Eingang.</p>';
        $mime1 = "Content-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: 8bit\r\n";

        $parsed = $this->parseFetch($this->buildFetch(
            from: 'fortbildung@apm.de',
            subject: 'Bewerbung',
            part1: $html,
            mime1: $mime1,
        ));

        $this->assertNotNull($parsed);
        $this->assertStringContainsString('Guten Tag Mehrnaz Kouhgard', (string) $parsed['body_text']);
        $this->assertStringNotContainsString('<meta', (string) $parsed['body_text']);
        $this->assertNotNull($parsed['body_html']);
    }

    public function test_cid_images_are_inlined_as_data_uris(): void
    {
        $client = new MinimalImapClient;
        $method = new ReflectionMethod(MinimalImapClient::class, 'rewriteCidImages');
        $method->setAccessible(true);

        $html = '<p>Hi</p><img src="cid:15Jahre-apm.png" alt="logo">';
        $map = ['15jahre-apm.png' => 'data:image/png;base64,aaa'];
        $out = $method->invoke($client, $html, $map);

        $this->assertStringContainsString('data:image/png;base64,aaa', $out);
        $this->assertStringNotContainsString('cid:15Jahre-apm.png', $out);
    }

    public function test_binary_image_decode_preserves_png_signature(): void
    {
        $client = new MinimalImapClient;
        $method = new ReflectionMethod(MinimalImapClient::class, 'decodeTransferBinary');
        $method->setAccessible(true);

        $png = "\x89PNG\r\n\x1a\n"."fake-png-bytes";
        $payload = chunk_split(base64_encode($png), 76, "\r\n");
        $mime = "Content-Type: image/png\r\nContent-Transfer-Encoding: base64\r\n";

        $decoded = $method->invoke($client, $payload, $mime);

        $this->assertSame($png, $decoded);
        $this->assertStringStartsWith("\x89PNG", $decoded);

        $dataUri = 'data:image/png;base64,'.base64_encode($decoded);
        // Full PNG magic is 8 bytes; with trailing payload base64 may regroup after "iVBORw0KGg".
        $this->assertStringStartsWith('data:image/png;base64,iVBORw0KGg', $dataUri);
        $this->assertStringNotContainsString('4oCwUE5H', $dataUri);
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
    private function parseFetch(string $fetch): ?array
    {
        $client = new MinimalImapClient;
        $method = new ReflectionMethod(MinimalImapClient::class, 'parseFetch');
        $method->setAccessible(true);

        /** @var array{provider_message_id: string, from_address: string, to_address: string, subject: string, body_text: string|null, body_html: string|null, received_at: string|null}|null $result */
        $result = $method->invoke($client, $fetch, '42');

        return $result;
    }

    private function buildFetch(
        string $from,
        string $subject,
        string $part1,
        ?string $mime1 = null,
        ?string $part2 = null,
        ?string $mime2 = null,
        string $to = 'm.kouhgard@gmx.net',
    ): string {
        $header = "From: {$from}\r\nTo: {$to}\r\nSubject: {$subject}\r\nDate: Wed, 10 Dec 2025 10:00:00 +0100\r\nMessage-ID: <test-mime@apm.de>\r\n";

        $chunks = [];
        $chunks[] = '* 1 FETCH (UID 42 BODY[HEADER.FIELDS (FROM TO SUBJECT DATE MESSAGE-ID)] {'.strlen($header)."}\n".$header;

        if ($mime1 !== null) {
            $chunks[] = 'BODY[1.MIME] {'.strlen($mime1)."}\n".$mime1;
        }
        if ($mime2 !== null) {
            $chunks[] = 'BODY[2.MIME] {'.strlen($mime2)."}\n".$mime2;
        }

        $chunks[] = 'BODY[1]<0> {'.strlen($part1)."}\n".$part1;

        if ($part2 !== null) {
            $chunks[] = 'BODY[2]<0> {'.strlen($part2)."}\n".$part2;
        }

        $chunks[] = ")\nA100 OK FETCH completed\n";

        return implode(' ', $chunks);
    }
}
