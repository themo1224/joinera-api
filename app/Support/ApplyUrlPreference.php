<?php

namespace App\Support;

/**
 * Prefer an off-board (company) apply URL over a board-hosted Easy-Apply link.
 * Board hosts are keyed by intake source (`azubiyo`, `ausbildung.de`, `arbeitsagentur.de`).
 */
class ApplyUrlPreference
{
    /**
     * @var array<string, list<string>>
     */
    private const BOARD_HOST_SUFFIXES = [
        'azubiyo' => ['azubiyo.de'],
        'ausbildung.de' => ['ausbildung.de'],
        'arbeitsagentur.de' => ['arbeitsagentur.de'],
    ];

    private const APPLY_PATH_HINT_RE = '/(apply|application|bewerb|karriere|career|jobs?|vacanc|stelle|jobdetail|applicationmethods)/i';

    public static function isBoardHost(string $source, string $url): bool
    {
        $host = self::hostOf($url);

        if ($host === null) {
            return false;
        }

        $suffixes = self::BOARD_HOST_SUFFIXES[$source] ?? [];

        foreach ($suffixes as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Classify where Mode B should open: company career page vs board Easy-Apply vs missing.
     *
     * @return 'company'|'board'|'missing'
     */
    public static function applyTarget(string $source, ?string $url): string
    {
        $normalized = self::normalizeHttpUrl($url);

        if ($normalized === null) {
            return 'missing';
        }

        return self::isBoardHost($source, $normalized) ? 'board' : 'company';
    }

    /**
     * True when Mode B can open a real company apply form (not board Easy-Apply, not a bare homepage).
     */
    public static function isUsableCompanyApplyUrl(string $source, ?string $url): bool
    {
        return self::companyApplyUrlIssue($source, $url) === null;
    }

    public static function companyApplyUrlIssue(string $source, ?string $url): ?string
    {
        $normalized = self::normalizeHttpUrl($url);

        if ($normalized === null) {
            return 'missing_company_apply_url';
        }

        if (self::isBoardHost($source, $normalized)) {
            return 'board_only_apply_url';
        }

        if (self::isBareHomepage($normalized)) {
            return 'homepage_only_apply_url';
        }

        if (self::isWeakCompanyRoot($normalized)) {
            return 'weak_company_apply_url';
        }

        return null;
    }

    /**
     * Company marketing homepage with no form path (e.g. https://www.employer.de/).
     */
    public static function isBareHomepage(?string $url): bool
    {
        $normalized = self::normalizeHttpUrl($url);

        if ($normalized === null) {
            return false;
        }

        $path = parse_url($normalized, PHP_URL_PATH);

        if (! is_string($path) || $path === '') {
            return true;
        }

        return rtrim($path, '/') === '';
    }

    public static function isWeakCompanyRoot(?string $url): bool
    {
        $normalized = self::normalizeHttpUrl($url);

        if ($normalized === null || self::isBareHomepage($normalized)) {
            return false;
        }

        $path = (string) (parse_url($normalized, PHP_URL_PATH) ?: '');
        $query = (string) (parse_url($normalized, PHP_URL_QUERY) ?: '');
        $segments = array_values(array_filter(explode('/', trim($path, '/')), static fn (string $s): bool => $s !== ''));

        if (count($segments) > 1) {
            return false;
        }

        return preg_match(self::APPLY_PATH_HINT_RE, $path.'?'.$query) !== 1;
    }

    /**
     * Prefer listing.apply_url, else listing.url — same rule Claim / Mode B use.
     */
    public static function listingApplyUrl(?string $applyUrl, ?string $listingUrl): ?string
    {
        foreach ([$applyUrl, $listingUrl] as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            $trimmed = trim($candidate);

            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return null;
    }

    public static function sanitizeStoredApplyUrl(string $source, ?string $url): ?string
    {
        $normalized = self::normalizeHttpUrl($url);

        if ($normalized === null) {
            return null;
        }

        return self::isUsableCompanyApplyUrl($source, $normalized) ? $normalized : null;
    }

    /**
     * Return the first off-board candidate; otherwise the first non-empty candidate (board fallback).
     * Never invents a URL.
     */
    public static function preferApplyUrl(string $source, ?string ...$candidates): ?string
    {
        $normalized = [];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            $trimmed = trim($candidate);

            if ($trimmed === '') {
                continue;
            }

            $normalized[] = $trimmed;
        }

        foreach ($normalized as $candidate) {
            if (! self::isBoardHost($source, $candidate)) {
                return $candidate;
            }
        }

        return $normalized[0] ?? null;
    }

    public static function preferStrongCompanyApplyUrl(string $source, ?string ...$candidates): ?string
    {
        foreach ($candidates as $candidate) {
            $normalized = self::sanitizeStoredApplyUrl($source, $candidate);

            if ($normalized !== null) {
                return $normalized;
            }
        }

        return null;
    }

    /**
     * True when incoming should replace existing: null/empty existing, or board existing + company incoming.
     */
    public static function shouldUpgradeApplyUrl(string $source, ?string $existing, ?string $incoming): bool
    {
        $incoming = self::sanitizeStoredApplyUrl($source, $incoming);

        if ($incoming === null) {
            return false;
        }

        $existing = self::normalizeHttpUrl($existing);

        if ($existing === null) {
            return true;
        }

        if (! self::isUsableCompanyApplyUrl($source, $existing)) {
            return true;
        }

        return false;
    }

    public static function normalizeHttpUrl(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }

        $trimmed = trim($url);
        $parts = parse_url($trimmed);

        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $scheme = strtolower((string) $parts['scheme']);

        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }

        return $trimmed;
    }

    private static function hostOf(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return null;
        }

        return strtolower($host);
    }
}
