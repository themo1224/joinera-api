<?php

namespace App\Services\Apply;

/**
 * Matcher: inbound GMX mail → employer apply receipt (not portal registration).
 * A6 — regex first; AI fallback when regex misses (signup still hard-rejected by regex).
 */
final class MatchMailboxApplyReceipt
{
    /**
     * Strong apply-receipt markers (DE/EN). Bare interest thanks alone is not enough.
     */
    private const RECEIPT_SUBJECT_RE =
        '/eingangsbest(?:ä|ae)tigung|bewerbung\s+(eingegangen|erhalten|best(?:ä|ae)tigt)|best(?:ä|ae)tigung\s+(ihrer\s+)?bewerbung|application\s+(received|confirmation|submitted)|thank\s+you\s+for\s+(your\s+)?(application|applying)|we\s+have\s+received\s+your\s+application|bewerbungseingang/iu';

    private const RECEIPT_BODY_RE =
        '/eingangsbest(?:ä|ae)tigung|bewerbung\s+(ist\s+)?(bei\s+uns\s+)?eingegangen|wir\s+haben\s+(ihre|deine)\s+bewerbung|ihre\s+bewerbung\s+(wurde\s+)?(erfolgreich\s+)?(?:übermittelt|uebermittelt|gesendet|eingegangen)|application\s+(has\s+been\s+)?(received|submitted)|thank\s+you\s+for\s+(your\s+)?(application|applying)|we\s+have\s+received\s+your\s+(application|documents)|unterlagen\s+(sind|wurden)\s+(bei\s+uns\s+)?(eingegangen|erhalten)/iu';

    /** BA / ATS account registration — never treat as apply success. */
    private const REJECT_SUBJECT_RE =
        '/registrierung\s+im\s+bewerberportal|registrierung\s+bei|account\s+(activation|verification)|passwort\s*(reset|zur[uü]ck)|kennwort|ersatzkennwort|willkommen\s+bei\s+gmx|freemail\s+postfach/iu';

    public function __construct(
        private readonly ?SuggestModeBMailReceipt $suggestMailReceipt = null,
    ) {
    }

    /**
     * @return array{ok: bool, reason: string, matched_phrase: string|null}
     */
    public function classify(string $subject, ?string $bodyText = null, ?string $fromAddress = null): array
    {
        $subject = trim($subject);
        $body = trim((string) $bodyText);

        if ($subject === '' && $body === '') {
            return ['ok' => false, 'reason' => 'empty', 'matched_phrase' => null];
        }

        if ($this->matches(self::REJECT_SUBJECT_RE, $subject) || $this->matches(self::REJECT_SUBJECT_RE, $body)) {
            return ['ok' => false, 'reason' => 'registration_or_account', 'matched_phrase' => null];
        }

        if ($this->matches(self::RECEIPT_SUBJECT_RE, $subject)) {
            return [
                'ok' => true,
                'reason' => 'subject_receipt',
                'matched_phrase' => mb_substr($subject, 0, 200),
            ];
        }

        if ($body !== '' && $this->matches(self::RECEIPT_BODY_RE, $body)) {
            preg_match(self::RECEIPT_BODY_RE, $body, $m);

            return [
                'ok' => true,
                'reason' => 'body_receipt',
                'matched_phrase' => mb_substr($m[0] ?? $body, 0, 200),
            ];
        }

        // A6 — AI fallback when regex has no hit.
        $suggest = $this->suggestMailReceipt ?? (app()->bound(SuggestModeBMailReceipt::class)
            ? app(SuggestModeBMailReceipt::class)
            : null);
        if ($suggest !== null) {
            $ai = $suggest->handle([
                'subject' => $subject,
                'body' => $body,
                'from' => $fromAddress,
            ]);
            if (($ai['source'] ?? null) === 'ai' && ($ai['kind'] ?? null) === 'apply_receipt') {
                return [
                    'ok' => true,
                    'reason' => 'ai_receipt',
                    'matched_phrase' => is_string($ai['matched_phrase'] ?? null)
                        ? mb_substr($ai['matched_phrase'], 0, 200)
                        : mb_substr($subject !== '' ? $subject : $body, 0, 200),
                ];
            }
            if (($ai['source'] ?? null) === 'ai' && ($ai['kind'] ?? null) === 'signup') {
                return ['ok' => false, 'reason' => 'registration_or_account', 'matched_phrase' => null];
            }
        }

        return ['ok' => false, 'reason' => 'not_receipt', 'matched_phrase' => null];
    }

    /**
     * Soft employer hint: from-domain overlaps listing apply/company host, or company name in subject/from.
     *
     * @param  array{company?: string|null, apply_url?: string|null, url?: string|null, title?: string|null}  $listing
     */
    public function employerAffinity(string $fromAddress, string $subject, array $listing): int
    {
        $score = 0;
        $fromHost = $this->emailHost($fromAddress);
        $hay = mb_strtolower($fromAddress.' '.$subject);

        $company = trim((string) ($listing['company'] ?? ''));
        if ($company !== '') {
            $bits = preg_split('/[\s\-_,.]+/u', mb_strtolower($company)) ?: [];
            foreach ($bits as $bit) {
                if (mb_strlen($bit) < 4) {
                    continue;
                }
                if (str_contains($hay, $bit)) {
                    $score += 2;
                    break;
                }
            }
        }

        foreach ([$listing['apply_url'] ?? null, $listing['url'] ?? null] as $url) {
            $host = $this->urlHost((string) $url);
            if ($host === '' || $fromHost === '') {
                continue;
            }
            if ($host === $fromHost || str_ends_with($fromHost, '.'.$host) || str_ends_with($host, '.'.$fromHost)) {
                $score += 3;
                break;
            }
            $fromRoot = $this->registrableHint($fromHost);
            $urlRoot = $this->registrableHint($host);
            if ($fromRoot !== '' && $fromRoot === $urlRoot) {
                $score += 3;
                break;
            }
        }

        return $score;
    }

    private function matches(string $pattern, string $text): bool
    {
        return $text !== '' && preg_match($pattern, $text) === 1;
    }

    private function emailHost(string $address): string
    {
        $address = trim(mb_strtolower($address));
        if (! str_contains($address, '@')) {
            return '';
        }

        return trim((string) substr($address, strrpos($address, '@') + 1), " \t\n\r\0\x0B>");
    }

    private function urlHost(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? mb_strtolower($host) : '';
    }

    private function registrableHint(string $host): string
    {
        $parts = array_values(array_filter(explode('.', $host)));
        if (count($parts) < 2) {
            return $host;
        }

        return $parts[count($parts) - 2];
    }
}
