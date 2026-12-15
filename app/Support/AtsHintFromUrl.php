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

    public const BUCKET_SUCCESSFACTORS = 'successfactors';

    public const BUCKET_UMANTIS = 'umantis';

    public const BUCKET_WORKDAY = 'workday';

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
        self::BUCKET_SUCCESSFACTORS,
        self::BUCKET_UMANTIS,
        self::BUCKET_WORKDAY,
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

        if (
            str_contains($host, 'successfactors')
            || str_contains($host, 'sapsf.')
            || str_ends_with($host, '.sapsf.eu')
            || str_ends_with($host, '.sapsf.com')
            || str_contains($host, 'p78quickapply')
            || str_contains($host, 'quickapply')
            || str_contains($haystack, 'successfactors.eu')
            || str_contains($haystack, 'successfactors.com')
            || str_contains($haystack, 'sapsf.eu')
            || str_contains($haystack, 'sapsf.com')
            || str_contains($haystack, 'career_job_req_id')
            || str_contains($haystack, '/talentcommunity/apply/')
            || str_contains($haystack, 'p78quickapply')
            || str_contains($haystack, 'quickapplyui')
            || str_contains($haystack, 'sfrecruiting')
            || preg_match('#\#/(attachment|personalinfo|personalinformation|jobdescription|questions|review)\b#i', $haystack) === 1
        ) {
            return self::BUCKET_SUCCESSFACTORS;
        }

        // Softgarden Career Site / Umantis white-label (e.g. karriere.drwolffgroup.com/Vacancies/.../Application/New).
        if (
            str_contains($host, 'umantis')
            || str_contains($haystack, '.umantis.')
            || preg_match('#/vacancies/[^/]+/application/#i', $haystack) === 1
        ) {
            return self::BUCKET_UMANTIS;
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

        if (
            str_contains($host, 'myworkdayjobs.com')
            || str_contains($host, 'workdayjobs.com')
            || str_contains($host, 'myworkday.com')
            || str_contains($haystack, 'myworkdayjobs.com')
            || str_contains($haystack, 'workdayjobs.com')
            || preg_match('/\bwd\d+\.myworkdayjobs\.com\b/i', $haystack) === 1
        ) {
            return self::BUCKET_WORKDAY;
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
