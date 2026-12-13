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
        if ($url === null || trim($url) === '') {
            return 'missing_company_apply_url';
        }

        $normalized = self::normalizeHttpUrl($url);

        if ($normalized === null) {
            return 'weak_company_apply_url';
        }

        if (self::isBoardHost($source, $normalized)) {
            return 'board_only_apply_url';
        }

        if (self::isTrackingOnlyApplyUrl($normalized)) {
            return 'weak_company_apply_url';
        }

        if (self::isBareHomepage($normalized)) {
            return 'homepage_only_apply_url';
        }

        if (self::isSearchResultsApplyUrl($normalized)) {
            return 'search_results_apply_url';
        }

        if (self::isWeakCompanyRoot($normalized)) {
            return 'weak_company_apply_url';
        }

        if (self::isDualStudyMarketingLanding($normalized)) {
            return 'weak_company_apply_url';
        }

        if (self::isInfoOrPolicyDecoyApplyUrl($normalized)) {
            return 'weak_company_apply_url';
        }

        if (self::isSuccessFactorsCareersHome($normalized)) {
            return 'weak_company_apply_url';
        }

        if (self::isStaticDownloadApplyUrl($normalized)) {
            return 'static_download_apply_url';
        }

        return null;
    }

    /**
     * SAP SuccessFactors / RMK careers portal shell with no job req — e.g.
     * https://career55.sapsf.eu/careers?company=helmag (not an apply form).
     */
    public static function isSuccessFactorsCareersHome(?string $url): bool
    {
        $normalized = self::normalizeHttpUrl($url);

        if ($normalized === null) {
            return false;
        }

        $host = strtolower(self::hostOf($normalized) ?? '');
        $path = strtolower((string) (parse_url($normalized, PHP_URL_PATH) ?: ''));
        $hay = $normalized;

        $sfHost =
            str_contains($host, 'successfactors')
            || str_contains($host, 'sapsf.')
            || str_ends_with($host, '.sapsf.eu')
            || str_ends_with($host, '.sapsf.com');

        if (! $sfHost && ! preg_match('#successfactors\.(eu|com)|sapsf\.(eu|com)#i', $hay)) {
            return false;
        }

        // Real job / application deep links are fine.
        if (
            preg_match('#career_job_req_id=|/job_application|/sfcareer/|/job/|/talentcommunity/apply/#i', $hay) === 1
        ) {
            return false;
        }

        $pathTrim = rtrim($path, '/') ?: '/';

        // Bare careers / career / home shells (company= only is fine; job ids already excluded above).
        return preg_match('#^/(careers?|home)?$#i', $pathTrim) === 1;
    }

    /**
     * Benefit / FAQ / video / legal links often appear next to "Bewerben" copy
     * (e.g. TVN-BA tarifvertrag, Bewerbungsportal Erklärvideo) and must not be
     * stored as the Mode B apply target.
     */
    public static function isInfoOrPolicyDecoyApplyUrl(?string $url): bool
    {
        $normalized = self::normalizeHttpUrl($url);

        if ($normalized === null) {
            return false;
        }

        $path = strtolower((string) (parse_url($normalized, PHP_URL_PATH) ?: ''));
        $fragment = strtolower((string) (parse_url($normalized, PHP_URL_FRAGMENT) ?: ''));
        $hay = $path.'#'.$fragment;

        if (preg_match(
            '#/(tarifvertrag|bewerbungsportal-erklaervideo|datenschutz|impressum|cookie|barrierefreiheit|erklaerung-zur-barrierefreiheit)(/|$|\#)#i',
            $hay,
        ) === 1) {
            return true;
        }

        // BA marketing root without a concrete posting / jobdetail / recruiting SPA path.
        $host = self::hostOf($normalized) ?? '';
        if (
            ($host === 'arbeitsagentur.de' || str_ends_with($host, '.arbeitsagentur.de'))
            && ! str_contains($host, 'recruiting.')
            && preg_match('#/(jobsuche/jobdetail|ausbildungssuche|stellenangebote)/#i', $path) !== 1
            && preg_match('#posting/\d+#i', $hay) !== 1
            && preg_match('#bakarriere#i', $path) === 1
        ) {
            return true;
        }

        return false;
    }

    /**
     * Dual-study program marketing pages (e.g. IST-Hochschule dualer-bachelor) — no Mode B form.
     * Azubiyo often exits to these landings; Staff cookie_wall is the wrong residual.
     */
    public static function isDualStudyMarketingLanding(?string $url): bool
    {
        $normalized = self::normalizeHttpUrl($url);

        if ($normalized === null) {
            return false;
        }

        $host = strtolower((string) (parse_url($normalized, PHP_URL_HOST) ?: ''));
        $path = strtolower((string) (parse_url($normalized, PHP_URL_PATH) ?: ''));
        $query = (string) (parse_url($normalized, PHP_URL_QUERY) ?: '');
        $hay = $path.'?'.$query;

        // Real apply/career paths stay eligible.
        if (preg_match(self::APPLY_PATH_HINT_RE, $hay) === 1) {
            return false;
        }

        // IST-Hochschule dual bachelor program pages (apps 6/7/8 cookie_wall cohort).
        if (
            ($host === 'ist-hochschule.de' || str_ends_with($host, '.ist-hochschule.de'))
            && preg_match('#/dualer-bachelor#', $path) === 1
        ) {
            return true;
        }

        // Generic dual-study marketing landing without apply-path hints.
        return preg_match('#/(dualer-bachelor|duales-studium)(/|$)#', $path) === 1;
    }

    /**
     * Brochure / CMS download assets (PDF, fileadmin uploads) — not an apply form.
     */
    public static function isStaticDownloadApplyUrl(?string $url): bool
    {
        $normalized = self::normalizeHttpUrl($url);

        if ($normalized === null) {
            return false;
        }

        $path = strtolower((string) (parse_url($normalized, PHP_URL_PATH) ?: ''));

        if (preg_match('/\.(pdf|docx?|xlsx?|pptx?|zip)(?:$|[?#])/i', $path) === 1) {
            return true;
        }

        return preg_match('#/(fileadmin|user_upload|downloads)(/|$)#i', $path) === 1;
    }

    /**
     * Portal search / Stellenangebote index pages (e.g. Niedersachsen ?suchwort=…) — not a form.
     */
    public static function isSearchResultsApplyUrl(?string $url): bool
    {
        $normalized = self::normalizeHttpUrl($url);

        if ($normalized === null) {
            return false;
        }

        $path = strtolower((string) (parse_url($normalized, PHP_URL_PATH) ?: ''));
        $query = (string) (parse_url($normalized, PHP_URL_QUERY) ?: '');
        parse_str($query, $params);

        if (self::hasConcreteJobParam($params)) {
            return false;
        }

        $basename = basename($path);
        $isListingIndex = preg_match(
            '/^(stellenangebote|jobboerse|jobsuche|stellenmarkt|search|suche)(\.html?)?$/i',
            $basename,
        ) === 1;

        $hasSearchQuery = self::hasSearchQueryParam($params);

        if ($isListingIndex && ($hasSearchQuery || $query !== '')) {
            return true;
        }

        $segments = array_values(array_filter(explode('/', trim($path, '/')), static fn (string $s): bool => $s !== ''));

        return $hasSearchQuery && count($segments) <= 1;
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

        parse_str($query, $params);

        if ($query !== '' && self::hasConcreteJobParam($params)) {
            return false;
        }

        if (count($segments) === 1) {
            $segment = $segments[0];

            // Long hyphenated slugs (e.g. dual-study landing pages) are job pages, not /de roots.
            if (strlen($segment) >= 20 && substr_count($segment, '-') >= 2) {
                return false;
            }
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

    /**
     * Click-tracker hosts, redirect/click paths, and wrappers whose query only
     * carries a nested http(s) URL. A real apply path plus utm_* stays usable.
     */
    public static function isTrackingOnlyApplyUrl(?string $url): bool
    {
        $normalized = self::normalizeHttpUrl($url);

        if ($normalized === null) {
            return false;
        }

        if (self::isKnownTrackerHost($normalized)) {
            return true;
        }

        $path = strtolower((string) (parse_url($normalized, PHP_URL_PATH) ?: ''));

        if (preg_match(self::APPLY_PATH_HINT_RE, $path) === 1 && ! self::isRedirectClickPath($normalized)) {
            return false;
        }

        if (self::isRedirectClickPath($normalized)) {
            return true;
        }

        return self::isNestedUrlWrapper($normalized);
    }

    /**
     * If $url is a tracking wrapper, return the nested http(s) target (no network).
     * Otherwise return the normalized URL, or null when there is nothing to unwrap.
     */
    public static function unwrapEmbeddedHttpUrl(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }

        $current = self::normalizeHttpUrl($url);

        if ($current === null) {
            return null;
        }

        for ($hop = 0; $hop < 3; $hop++) {
            if (! self::isTrackingOnlyApplyUrl($current)) {
                return $current;
            }

            $embedded = self::extractEmbeddedHttpUrl($current);

            if ($embedded === null || strcasecmp($embedded, $current) === 0) {
                return $current;
            }

            $current = $embedded;
        }

        return $current;
    }

    public static function sanitizeStoredApplyUrl(string $source, ?string $url): ?string
    {
        $unwrapped = self::unwrapEmbeddedHttpUrl($url);
        $normalized = self::normalizeHttpUrl($unwrapped ?? $url);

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

    private static function isKnownTrackerHost(string $url): bool
    {
        $host = self::hostOf($url);

        if ($host === null) {
            return false;
        }

        return $host === 'aplitrak.com' || str_ends_with($host, '.aplitrak.com');
    }

    private static function isRedirectClickPath(string $url): bool
    {
        $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?: ''));
        $segments = array_values(array_filter(
            explode('/', trim($path, '/')),
            static fn (string $segment): bool => $segment !== '',
        ));
        $needles = ['redirect', 'out', 'click', 'track'];

        foreach ($segments as $segment) {
            $bare = preg_replace('/\.(php|html?|aspx)$/i', '', $segment) ?? $segment;

            if (in_array($bare, $needles, true)) {
                return true;
            }
        }

        return false;
    }

    private static function isNestedUrlWrapper(string $url): bool
    {
        $query = (string) (parse_url($url, PHP_URL_QUERY) ?: '');

        if ($query === '') {
            return false;
        }

        parse_str($query, $params);
        $embeddedKeys = ['url', 'redirect', 'redirect_url', 'target', 'dest', 'destination', 'goto', 'link', 'u', 'q'];
        $foundEmbedded = false;
        $otherSubstantive = false;

        foreach ($params as $key => $value) {
            $key = strtolower((string) $key);

            if (self::isTrackingQueryKey($key)) {
                continue;
            }

            if (in_array($key, $embeddedKeys, true) && self::queryValueIsHttpUrl($value)) {
                $foundEmbedded = true;

                continue;
            }

            if (self::queryValuePresent($value)) {
                $otherSubstantive = true;
            }
        }

        return $foundEmbedded && ! $otherSubstantive;
    }

    private static function extractEmbeddedHttpUrl(string $url): ?string
    {
        $query = (string) (parse_url($url, PHP_URL_QUERY) ?: '');

        if ($query === '') {
            return null;
        }

        parse_str($query, $params);
        $embeddedKeys = ['url', 'redirect', 'redirect_url', 'target', 'dest', 'destination', 'goto', 'link', 'u', 'q'];
        $byKey = [];

        foreach ($params as $key => $value) {
            $byKey[strtolower((string) $key)] = $value;
        }

        foreach ($embeddedKeys as $key) {
            if (! array_key_exists($key, $byKey) || ! self::queryValueIsHttpUrl($byKey[$key])) {
                continue;
            }

            $normalized = self::normalizeHttpUrl(trim((string) $byKey[$key]));

            if ($normalized !== null) {
                return $normalized;
            }
        }

        return null;
    }

    private static function isTrackingQueryKey(string $key): bool
    {
        if (str_starts_with($key, 'utm_')) {
            return true;
        }

        return in_array($key, [
            'gclid',
            'fbclid',
            'mc_eid',
            'mc_cid',
            'ref',
            'referrer',
            'yclid',
            'msclkid',
            'adid',
            'gad_source',
            'gbraid',
            'wbraid',
        ], true);
    }

    private static function queryValueIsHttpUrl(mixed $value): bool
    {
        return is_string($value) && self::normalizeHttpUrl(trim($value)) !== null;
    }

    private static function queryValuePresent(mixed $value): bool
    {
        if (is_string($value)) {
            return trim($value) !== '';
        }

        return is_numeric($value);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private static function hasConcreteJobParam(array $params): bool
    {
        $concreteKeys = [
            'jobid',
            'job_id',
            'stelleid',
            'stelle_id',
            'vacancyid',
            'vacancy_id',
            'positionid',
            'position_id',
            'requisitionid',
            'postingid',
            'wid',
            'wdid',
            'jp',
            'career_job_req_id',
            'jobreqid',
        ];

        foreach ($params as $key => $value) {
            if (! in_array(strtolower((string) $key), $concreteKeys, true)) {
                continue;
            }

            if (is_string($value) && trim($value) !== '') {
                return true;
            }

            if (is_numeric($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private static function hasSearchQueryParam(array $params): bool
    {
        $searchKeys = ['suchwort', 'search', 'query', 'q', 'fulltext', 'keywords', 'keyword', 'suche'];

        foreach ($params as $key => $value) {
            if (! in_array(strtolower((string) $key), $searchKeys, true)) {
                continue;
            }

            if (is_string($value) && trim($value) !== '') {
                return true;
            }

            if (is_numeric($value)) {
                return true;
            }
        }

        return false;
    }
}
