<?php

namespace App\Services\ArbeitsagenturDe;

use App\Contracts\ArbeitsagenturDeHttpClient;
use App\Enums\ListingKind;
use App\Models\Listing;
use App\Support\ApplyUrlPreference;

/**
 * Re-fetch BA detail API at claim time when a listing still has a board portal URL
 * or a missing/weaker apply_url than the API exposes (homepage / externeUrl).
 */
class ArbeitsagenturDeListingApplyUrlUpgrader
{
    public function __construct(
        private readonly ArbeitsagenturDeHttpClient $http,
    ) {}

    /**
     * @return 'company'|'board'|'missing'
     */
    public function upgradeListingApplyUrl(Listing $listing): string
    {
        $source = (string) ($listing->source ?: 'arbeitsagentur.de');

        if ($source !== 'arbeitsagentur.de') {
            $current = $listing->apply_url ?: $listing->url;

            return ApplyUrlPreference::applyTarget($source, is_string($current) ? $current : null);
        }

        $stored = ApplyUrlPreference::normalizeHttpUrl($listing->apply_url);

        if (
            $stored !== null
            && ApplyUrlPreference::applyTarget($source, $stored) === 'company'
            && ApplyUrlPreference::isUsableCompanyApplyUrl($source, $stored)
        ) {
            return 'company';
        }

        $refreshed = $this->fetchUsableCompanyApplyUrl($listing);

        if ($refreshed === null) {
            $current = $listing->apply_url ?: $listing->url;

            return ApplyUrlPreference::applyTarget($source, is_string($current) ? $current : null);
        }

        try {
            $listing->apply_url = $refreshed;
            $listing->save();
        } catch (\Throwable) {
            $listing->refresh();

            $current = $listing->apply_url ?: $listing->url;

            return ApplyUrlPreference::applyTarget($source, is_string($current) ? $current : null);
        }

        return 'company';
    }

    private function fetchUsableCompanyApplyUrl(Listing $listing): ?string
    {
        $externalId = is_string($listing->external_id) ? trim($listing->external_id) : '';

        if ($externalId === '') {
            return null;
        }

        $kind = $listing->kind === ListingKind::Job ? 'job' : 'ausbildung';

        try {
            $body = $this->http->get($this->detailApiUrl($kind, $externalId));
        } catch (\Throwable) {
            return null;
        }

        $json = json_decode($body, true);

        if (! is_array($json)) {
            return null;
        }

        if ($kind === 'job') {
            return ApplyUrlPreference::preferStrongCompanyApplyUrl(
                'arbeitsagentur.de',
                ApplyUrlPreference::unwrapEmbeddedHttpUrl($this->nonEmptyString($json['externeUrl'] ?? null)),
                ApplyUrlPreference::unwrapEmbeddedHttpUrl($this->nonEmptyString($json['allianzpartnerUrl'] ?? null)),
            );
        }

        $angebot = is_array($json['angebot'] ?? null) ? $json['angebot'] : [];
        $anbieter = $this->resolveBildungsanbieter($json, $angebot);
        $homepage = $this->nonEmptyString($anbieter['homepage'] ?? null);
        $homepageUrl = null;

        if ($homepage !== null) {
            $homepageUrl = str_starts_with($homepage, 'http') ? $homepage : 'https://'.$homepage;
        }

        return ApplyUrlPreference::preferStrongCompanyApplyUrl(
            'arbeitsagentur.de',
            ApplyUrlPreference::unwrapEmbeddedHttpUrl($homepageUrl),
            ApplyUrlPreference::unwrapEmbeddedHttpUrl(
                $this->firstExternalHttpUrl($this->nonEmptyString($angebot['inhalt'] ?? null)),
            ),
        );
    }

    private function detailApiUrl(string $kind, string $externalId): string
    {
        if ($kind === 'job') {
            $base = rtrim((string) config(
                'joinera.sites.adapters.arbeitsagentur_de.jobs_base_url',
                'https://rest.arbeitsagentur.de/jobboerse/jobsuche-service',
            ), '/');

            return $base.'/pc/v4/jobdetails/'.rawurlencode(base64_encode($externalId));
        }

        $base = rtrim((string) config(
            'joinera.sites.adapters.arbeitsagentur_de.ausbildung_base_url',
            'https://rest.arbeitsagentur.de/infosysbub/absuche',
        ), '/');

        return $base.'/pc/v1/ausbildungsangebot/'.rawurlencode($externalId);
    }

    /**
     * @param  array<string, mixed>  $container
     * @param  array<string, mixed>  $angebot
     * @return array<string, mixed>
     */
    private function resolveBildungsanbieter(array $container, array $angebot): array
    {
        if (is_array($container['bildungsanbieter'] ?? null)) {
            return $container['bildungsanbieter'];
        }

        if (is_array($angebot['bildungsanbieter'] ?? null)) {
            return $angebot['bildungsanbieter'];
        }

        return [];
    }

    private function firstExternalHttpUrl(?string $html): ?string
    {
        if ($html === null || $html === '') {
            return null;
        }

        if (preg_match_all('#https?://[^\s<>"\'\)]+#i', $html, $matches) !== 1) {
            return null;
        }

        foreach ($matches[0] as $candidate) {
            $candidate = ApplyUrlPreference::unwrapEmbeddedHttpUrl(rtrim($candidate, '.,;')) ?? rtrim($candidate, '.,;');

            if (ApplyUrlPreference::isBoardHost('arbeitsagentur.de', $candidate)) {
                continue;
            }

            $normalized = ApplyUrlPreference::sanitizeStoredApplyUrl('arbeitsagentur.de', $candidate);

            if ($normalized !== null) {
                return $normalized;
            }
        }

        return null;
    }

    private function nonEmptyString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}