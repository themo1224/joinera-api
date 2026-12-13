<?php

namespace App\Support;

/**
 * Builds keyword-scoped board search URLs from taxonomy Suchbegriffe.
 * Bare board roots (stellenmarkt/, suche/) are bases only — not crawl targets.
 */
final class IntakeSearchUrlBuilder
{
    /**
     * @return list<string>
     */
    public static function terms(): array
    {
        $configured = config('joinera.sites.intake_search_terms');
        if (is_array($configured) && $configured !== []) {
            $terms = [];
            foreach ($configured as $term) {
                if (! is_string($term)) {
                    continue;
                }
                $term = trim($term);
                if ($term !== '') {
                    $terms[] = $term;
                }
            }

            if ($terms !== []) {
                return array_values(array_unique($terms));
            }
        }

        return IndustryTaxonomy::intakeSearchTerms();
    }

    public static function azubiyoSearchUrl(string $baseUrl, string $term, int $page): string
    {
        $base = rtrim($baseUrl, '/').'/';
        $path = $page <= 1 ? $base : rtrim($base, '/').'/'.$page.'/';

        return self::withQuery($path, ['q' => $term]);
    }

    public static function ausbildungDeSearchUrl(string $baseUrl, string $term, int $page): string
    {
        $query = ['q' => $term];
        if ($page > 1) {
            $query['page'] = $page;
        }

        return self::withQuery($baseUrl, $query);
    }

    /**
     * @param  array<string, scalar>  $extra
     */
    public static function arbeitsagenturJobsUrl(string $jobsBaseUrl, string $term, int $page, array $extra = []): string
    {
        $base = rtrim($jobsBaseUrl, '/');

        return $base.'/pc/v6/jobs?'.http_build_query([
            'angebotsart' => 1,
            'was' => $term,
            'page' => $page,
            'size' => 25,
            ...$extra,
        ]);
    }

    /**
     * @param  array<string, scalar>  $extra
     */
    public static function arbeitsagenturAusbildungUrl(string $ausbildungBaseUrl, string $term, int $page, array $extra = []): string
    {
        $base = rtrim($ausbildungBaseUrl, '/');

        return $base.'/pc/v1/ausbildungsangebot?'.http_build_query([
            'sty' => 0,
            'was' => $term,
            'page' => max(0, $page - 1),
            'size' => 20,
            ...$extra,
        ]);
    }

    /**
     * @param  array<string, scalar>  $query
     */
    private static function withQuery(string $url, array $query): string
    {
        $parts = parse_url($url);
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? '';
        $path = $parts['path'] ?? '/';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $existing = [];

        if (isset($parts['query'])) {
            parse_str($parts['query'], $existing);
        }

        $merged = array_merge($existing, $query);

        return $scheme.'://'.$host.$port.$path.'?'.http_build_query($merged);
    }
}
