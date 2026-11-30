<?php

namespace App\Support;

/**
 * Plan 44 — map company apply URLs to ATS buckets for live-proof reporting.
 * Buckets align with browser-worker fixtures/real-sites-catalog.json ats_hint values,
 * plus swisslife (Softgarden white-label) and other.
 */
final class AtsHintFromUrl
{
    public const BUCKET_SOFTGARDEN = 'softgarden';

    public const BUCKET_PERSONIO = 'personio';

    public const BUCKET_RECRUITEE = 'recruitee';

    public const BUCKET_ONLYFY = 'onlyfy';

    public const BUCKET_SWISSLIFE = 'swisslife';

    public const BUCKET_OTHER = 'other';

    /**
     * Softgarden curated stretch slice: Softgarden CDN + Swiss Life white-label.
     *
     * @var list<string>
     */
    public const SOFTGARDEN_CURATED = [
        self::BUCKET_SOFTGARDEN,
        self::BUCKET_SWISSLIFE,
    ];

    /**
     * @var list<string>
     */
    public const ALL_BUCKETS = [
        self::BUCKET_SOFTGARDEN,
        self::BUCKET_PERSONIO,
        self::BUCKET_RECRUITEE,
        self::BUCKET_ONLYFY,
        self::BUCKET_SWISSLIFE,
        self::BUCKET_OTHER,
    ];

    public function infer(?string $url): string
    {
        $value = trim((string) $url);
        if ($value === '') {
            return self::BUCKET_OTHER;
        }

        $host = strtolower((string) (parse_url($value, PHP_URL_HOST) ?? ''));
        $haystack = strtolower($value);

        if ($host === '' && ! str_contains($haystack, '://')) {
            $host = strtolower((string) (parse_url('https://'.$value, PHP_URL_HOST) ?? ''));
        }

        if ($host !== '' && (str_contains($host, 'swisslife-select') || str_contains($host, 'swisslife'))) {
            return self::BUCKET_SWISSLIFE;
        }

        if (
            str_contains($host, 'softgarden')
            || str_contains($haystack, 'softgarden.io')
            || str_contains($haystack, 'softgarden.de')
            || str_contains($haystack, 'jobdb.softgarden')
        ) {
            return self::BUCKET_SOFTGARDEN;
        }

        if (str_contains($host, 'personio') || str_contains($haystack, 'jobs.personio')) {
            return self::BUCKET_PERSONIO;
        }

        if (str_contains($host, 'recruitee') || str_contains($haystack, 'recruitee.com')) {
            return self::BUCKET_RECRUITEE;
        }

        if (
            str_contains($host, 'onlyfy')
            || str_contains($host, 'xing.com')
            || str_contains($haystack, 'onlyfy')
        ) {
            return self::BUCKET_ONLYFY;
        }

        return self::BUCKET_OTHER;
    }

    public function normalizeHint(?string $hint): string
    {
        $value = strtolower(trim((string) $hint));
        if ($value === '' || $value === 'unknown') {
            return self::BUCKET_OTHER;
        }

        if (in_array($value, self::ALL_BUCKETS, true)) {
            return $value;
        }

        return self::BUCKET_OTHER;
    }

    public function isSoftgardenCurated(string $bucket): bool
    {
        return in_array($bucket, self::SOFTGARDEN_CURATED, true);
    }
}
