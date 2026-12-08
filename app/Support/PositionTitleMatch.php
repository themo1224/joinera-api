<?php

namespace App\Support;

/**
 * Shared preferred_occupation vs listing title overlap quality.
 *
 * @phpstan-type Quality 'strong'|'partial'|'none'
 */
final class PositionTitleMatch
{
    /** @var list<string> */
    private const STOP_TOKENS = [
        'als', 'der', 'die', 'das', 'und', 'oder', 'für', 'fur', 'mit', 'von', 'zum', 'zur',
        'im', 'in', 'am', 'an', 'auf', 'bei', 'the', 'and', 'or', 'for', 'with', 'a', 'an',
        'mwd', 'wmd', 'dn', 'gn', 'all', 'genders', 'divers',
        // Generic DE Ausbildung ladder words — too weak alone for occupation overlap.
        'fachkraft', 'helfer', 'helferin', 'assistent', 'assistentin', 'ausbildung',
        'auszubildender', 'auszubildende', 'azubi',
    ];

    /**
     * @return Quality|null null when occupation is blank (cannot evaluate)
     */
    public static function quality(?string $preferredOccupation, ?string $listingTitle): ?string
    {
        $occupation = self::normalizeLabel($preferredOccupation);
        if ($occupation === null) {
            return null;
        }

        $title = self::normalizeLabel($listingTitle) ?? '';

        return self::qualityNormalized($occupation, $title);
    }

    /**
     * @return Quality
     */
    public static function qualityNormalized(string $occupation, string $title): string
    {
        if ($title === '') {
            return 'none';
        }

        if (
            $occupation === $title
            || str_contains($title, $occupation)
            || str_contains($occupation, $title)
        ) {
            return 'strong';
        }

        $occTokens = self::tokens($occupation);
        $titleTokens = self::tokens($title);
        if ($occTokens === [] || $titleTokens === []) {
            return 'none';
        }

        $titleSet = array_fill_keys($titleTokens, true);
        $hits = 0;
        foreach ($occTokens as $token) {
            if (isset($titleSet[$token])) {
                $hits++;
            }
        }

        if ($hits === count($occTokens)) {
            return 'strong';
        }
        if ($hits >= 1) {
            return 'partial';
        }

        // Fuzzy: occupation token is a prefix/substring of a title token (or reverse).
        foreach ($occTokens as $occToken) {
            foreach ($titleTokens as $titleToken) {
                if (
                    str_contains($titleToken, $occToken)
                    || str_contains($occToken, $titleToken)
                ) {
                    return 'partial';
                }
            }
        }

        return 'none';
    }

    public static function normalizeLabel(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim(mb_strtolower($value));
        if ($trimmed === '') {
            return null;
        }

        // Drop common gender markers and punctuation for comparison.
        $trimmed = preg_replace('/\([^)]*\)/u', ' ', $trimmed) ?? $trimmed;
        $trimmed = preg_replace('/\bm\/w\/d\b|\bw\/m\/d\b|\b\(mwd\)\b/u', ' ', $trimmed) ?? $trimmed;
        $trimmed = preg_replace('/[^\p{L}\p{N}\s\/+\-]/u', ' ', $trimmed) ?? $trimmed;
        $trimmed = preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed;
        $trimmed = trim($trimmed);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @return list<string>
     */
    public static function tokens(string $normalized): array
    {
        $parts = preg_split('/[\s\/|,;:+\-]+/u', $normalized) ?: [];
        $tokens = [];
        foreach ($parts as $part) {
            $token = trim($part);
            if ($token === '' || mb_strlen($token) < 3) {
                continue;
            }
            if (in_array($token, self::STOP_TOKENS, true)) {
                continue;
            }
            $tokens[] = $token;
        }

        return array_values(array_unique($tokens));
    }
}
