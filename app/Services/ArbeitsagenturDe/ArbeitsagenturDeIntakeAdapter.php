<?php

namespace App\Services\ArbeitsagenturDe;

use App\Contracts\ArbeitsagenturDeHttpClient;
use App\Contracts\SiteIntakeAdapter;
use App\Support\ApplyUrlPreference;
use App\Support\IntakeLookback;
use App\Support\IntakeSearchUrlBuilder;
use RuntimeException;

/**
 * Source key MUST be exactly `arbeitsagentur.de` when registering / upserting.
 *
 * Dual-channel JSON APIs:
 * - Jobbörse → kind=job; external_id = refnr / referenznummer
 * - Ausbildungssuche → kind=ausbildung; external_id = termin id
 *
 * Keyword crawl: IndustryTaxonomy Suchbegriffe via was={term}.
 * Pagination: max_pages applies per channel per keyword (default 20).
 * Jobs page starts at 1; Ausbildungssuche API page starts at 0.
 * Stops a keyword/channel on empty page, zero new ids within that
 * keyword+channel (page replay), or (jobs) when every dated list item is
 * older than JOINERA_INTAKE_LOOKBACK_DAYS. Cross-keyword overlap must not
 * abort deeper pages of later terms.
 */
class ArbeitsagenturDeIntakeAdapter implements SiteIntakeAdapter
{
    private const CHANNEL_JOBS = 'jobs';

    private const CHANNEL_AUSBILDUNG = 'ausbildung';

    public function __construct(
        private readonly ArbeitsagenturDeHttpClient $http,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function search(): array
    {
        $maxPages = max(1, (int) config('joinera.sites.adapters.arbeitsagentur_de.max_pages', 20));
        // Keep parsed rows only — storing every JSON body OOMs deep crawls.
        $items = [];
        $seenIds = [];

        foreach (IntakeSearchUrlBuilder::terms() as $term) {
            foreach ([self::CHANNEL_JOBS, self::CHANNEL_AUSBILDUNG] as $channel) {
                $keywordSeenIds = [];

                for ($page = 1; $page <= $maxPages; $page++) {
                    $url = $this->searchPageUrl($channel, $page, $term);
                    $body = $this->http->get($url);
                    $pageItems = $this->parseChannelBody($body, $channel);
                    unset($body);

                    if ($pageItems === []) {
                        break;
                    }

                    $newCount = 0;

                    foreach ($pageItems as $item) {
                        $id = (string) ($item['external_id'] ?? '');

                        if ($id === '' || isset($keywordSeenIds[$id])) {
                            continue;
                        }

                        $keywordSeenIds[$id] = true;
                        $newCount++;
                    }

                    if ($newCount === 0) {
                        break;
                    }

                    // Jobs list exposes publication dates — stop once the page is
                    // entirely older than lookback (newest-first). Do not keep a
                    // fully-stale page. Ausbildungssuche rows often omit dates.
                    if (
                        $channel === self::CHANNEL_JOBS
                        && IntakeLookback::pageIsPastLookback(array_column($pageItems, 'list_posted_at'))
                    ) {
                        break;
                    }

                    foreach ($pageItems as $item) {
                        $id = (string) ($item['external_id'] ?? '');

                        if ($id === '' || isset($seenIds[$id])) {
                            continue;
                        }

                        $seenIds[$id] = true;
                        $items[] = $item;
                    }
                }
            }
        }

        return [
            'items' => $items,
        ];
    }

    /**
     * @param  array<string, mixed>  $searchResult
     * @return list<array<string, mixed>>
     */
    public function parseList(array $searchResult): array
    {
        if (isset($searchResult['items']) && is_array($searchResult['items'])) {
            /** @var list<array<string, mixed>> $items */
            $items = array_values(array_filter(
                $searchResult['items'],
                static fn (mixed $row): bool => is_array($row),
            ));

            return $items;
        }

        $items = [];
        $seenIds = [];

        if (isset($searchResult['pages']) && is_array($searchResult['pages'])) {
            foreach ($searchResult['pages'] as $page) {
                if (! is_array($page) || ! is_string($page['body'] ?? null)) {
                    continue;
                }

                $channel = (string) ($page['channel'] ?? '');

                if ($channel !== self::CHANNEL_JOBS && $channel !== self::CHANNEL_AUSBILDUNG) {
                    continue;
                }

                foreach ($this->parseChannelBody($page['body'], $channel) as $item) {
                    $id = (string) ($item['external_id'] ?? '');

                    if ($id === '' || isset($seenIds[$id])) {
                        continue;
                    }

                    $seenIds[$id] = true;
                    $items[] = $item;
                }
            }

            return $items;
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $listItem
     * @return array<string, mixed>
     */
    public function parseDetail(array $listItem): array
    {
        $kind = $this->nonEmptyString($listItem['kind'] ?? null);
        $externalId = $this->nonEmptyString($listItem['external_id'] ?? null);
        $url = $this->nonEmptyString($listItem['url'] ?? null);

        if ($kind === null || $externalId === null) {
            throw new RuntimeException('Arbeitsagentur.de list item is missing kind or external_id for parseDetail.');
        }

        if ($url === null) {
            throw new RuntimeException('Arbeitsagentur.de list item is missing url for parseDetail.');
        }

        $detailUrl = $this->detailApiUrl($kind, $externalId);
        $body = $this->http->get($detailUrl);
        $json = $this->decodeJsonObject($body);

        if ($kind === 'job') {
            return $this->mapJobsDetail($json, $listItem, $externalId, $url);
        }

        return $this->mapAusbildungDetail($json, $listItem, $externalId, $url);
    }

    private function searchPageUrl(string $channel, int $page, string $term): string
    {
        if ($channel === self::CHANNEL_JOBS) {
            $base = (string) config(
                'joinera.sites.adapters.arbeitsagentur_de.jobs_base_url',
                'https://rest.arbeitsagentur.de/jobboerse/jobsuche-service',
            );

            return IntakeSearchUrlBuilder::arbeitsagenturJobsUrl($base, $term, $page);
        }

        $base = (string) config(
            'joinera.sites.adapters.arbeitsagentur_de.ausbildung_base_url',
            'https://rest.arbeitsagentur.de/infosysbub/absuche',
        );

        return IntakeSearchUrlBuilder::arbeitsagenturAusbildungUrl($base, $term, $page);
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
     * @return list<array<string, mixed>>
     */
    private function parseChannelBody(string $body, string $channel): array
    {
        if ($body === '') {
            return [];
        }

        $json = $this->decodeJsonObject($body);

        if ($channel === self::CHANNEL_JOBS) {
            return $this->parseJobsList($json);
        }

        return $this->parseAusbildungList($json);
    }

    /**
     * @param  array<string, mixed>  $json
     * @return list<array<string, mixed>>
     */
    private function parseJobsList(array $json): array
    {
        // Live v6 uses ergebnisliste; older captures used stellenangebote.
        $rows = $json['ergebnisliste'] ?? $json['stellenangebote'] ?? null;

        if (! is_array($rows)) {
            return [];
        }

        $portal = $this->portalBaseUrl();
        $items = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $externalId = $this->nonEmptyString($row['referenznummer'] ?? null)
                ?? $this->nonEmptyString($row['refnr'] ?? null);

            if ($externalId === null) {
                continue;
            }

            $url = $this->jobsListUrl($row, $portal, $externalId);

            if ($url === null) {
                continue;
            }

            $items[] = [
                'external_id' => $externalId,
                'url' => $url,
                'title' => $this->nonEmptyString($row['stellenangebotsTitel'] ?? null)
                    ?? $this->nonEmptyString($row['beruf'] ?? null)
                    ?? $this->nonEmptyString($row['titel'] ?? null)
                    ?? $this->nonEmptyString($row['hauptberuf'] ?? null),
                'company' => $this->nonEmptyString($row['firma'] ?? null)
                    ?? $this->nonEmptyString($row['arbeitgeber'] ?? null),
                'city' => $this->jobsListCity($row),
                'kind' => 'job',
                'list_posted_at' => $this->nonEmptyString($row['datumErsteVeroeffentlichung'] ?? null)
                    ?? $this->nonEmptyString($row['aktuelleVeroeffentlichungsdatum'] ?? null)
                    ?? $this->nonEmptyString($row['ersteVeroeffentlichungsdatum'] ?? null),
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $json
     * @return list<array<string, mixed>>
     */
    private function parseAusbildungList(array $json): array
    {
        $rows = data_get($json, '_embedded.termine');

        if (! is_array($rows)) {
            return [];
        }

        $portal = $this->portalBaseUrl();
        $items = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $id = $row['id'] ?? null;

            if ($id === null || $id === '' || ! is_scalar($id)) {
                continue;
            }

            $externalId = (string) $id;
            $url = $portal.'/ausbildungssuche/ausbildungsangebot/'.rawurlencode($externalId);
            $angebot = is_array($row['angebot'] ?? null) ? $row['angebot'] : [];
            $anbieter = $this->resolveBildungsanbieter($row, $angebot);

            $items[] = [
                'external_id' => $externalId,
                'url' => $url,
                'title' => $this->nonEmptyString($angebot['titel'] ?? null),
                'company' => $this->nonEmptyString($anbieter['name'] ?? null),
                'city' => $this->ausbildungCity($row, $anbieter),
                'kind' => 'ausbildung',
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $json
     * @param  array<string, mixed>  $listItem
     * @return array<string, mixed>
     */
    private function mapJobsDetail(array $json, array $listItem, string $externalId, string $url): array
    {
        $title = $this->nonEmptyString($json['stellenangebotsTitel'] ?? null)
            ?? $this->nonEmptyString($json['titel'] ?? null)
            ?? $this->nonEmptyString($listItem['title'] ?? null);

        $company = $this->nonEmptyString($json['firma'] ?? null)
            ?? $this->nonEmptyString($json['arbeitgeber'] ?? null)
            ?? $this->nonEmptyString($listItem['company'] ?? null);

        $city = $this->jobsDetailCity($json)
            ?? $this->nonEmptyString($listItem['city'] ?? null);

        $description = $this->nonEmptyString($json['stellenangebotsBeschreibung'] ?? null)
            ?? $this->nonEmptyString($json['stellenbeschreibung'] ?? null);

        $applyUrl = ApplyUrlPreference::preferStrongCompanyApplyUrl(
            'arbeitsagentur.de',
            ApplyUrlPreference::unwrapEmbeddedHttpUrl($this->nonEmptyString($json['externeUrl'] ?? null)),
            ApplyUrlPreference::unwrapEmbeddedHttpUrl($this->nonEmptyString($json['allianzpartnerUrl'] ?? null)),
        );

        $postedAt = $this->nonEmptyString($json['datumErsteVeroeffentlichung'] ?? null)
            ?? $this->nonEmptyString($json['aktuelleVeroeffentlichungsdatum'] ?? null)
            ?? $this->nonEmptyString($json['ersteVeroeffentlichungsdatum'] ?? null)
            ?? $this->jobsPostedAtFromZeitraum($json);

        $category = $this->nonEmptyString($json['branche'] ?? null)
            ?? $this->nonEmptyString($json['branchengruppe'] ?? null)
            ?? $this->nonEmptyString($json['hauptberuf'] ?? null);

        return [
            'external_id' => $externalId,
            'kind' => 'job',
            'title' => $title,
            'company' => $company,
            'city' => $city,
            'url' => $url,
            'apply_url' => $applyUrl,
            'description' => $description,
            'language_requirement' => null,
            'education_requirement' => null,
            'country' => 'DE',
            'posted_at' => $postedAt,
            'category' => $category,
        ];
    }

    /**
     * @param  array<string, mixed>  $json
     * @param  array<string, mixed>  $listItem
     * @return array<string, mixed>
     */
    private function mapAusbildungDetail(array $json, array $listItem, string $externalId, string $url): array
    {
        $angebot = is_array($json['angebot'] ?? null) ? $json['angebot'] : [];
        $anbieter = $this->resolveBildungsanbieter($json, $angebot);

        $title = $this->nonEmptyString($angebot['titel'] ?? null)
            ?? $this->nonEmptyString($listItem['title'] ?? null);

        $company = $this->nonEmptyString($anbieter['name'] ?? null)
            ?? $this->nonEmptyString($listItem['company'] ?? null);

        $city = $this->ausbildungCity($json, $anbieter)
            ?? $this->nonEmptyString($listItem['city'] ?? null);

        $description = $this->nonEmptyString($angebot['inhalt'] ?? null);
        $education = $this->extractAusbildungEducation($angebot);
        $homepage = $this->nonEmptyString($anbieter['homepage'] ?? null);
        $homepageUrl = null;

        if ($homepage !== null) {
            $homepageUrl = str_starts_with($homepage, 'http') ? $homepage : 'https://'.$homepage;
        }

        $applyUrl = ApplyUrlPreference::preferStrongCompanyApplyUrl(
            'arbeitsagentur.de',
            ApplyUrlPreference::unwrapEmbeddedHttpUrl($homepageUrl),
            ApplyUrlPreference::unwrapEmbeddedHttpUrl(
                $this->firstExternalHttpUrlInText($this->nonEmptyString($angebot['inhalt'] ?? null)),
            ),
        );

        return [
            'external_id' => $externalId,
            'kind' => 'ausbildung',
            'title' => $title,
            'company' => $company,
            'city' => $city,
            'url' => $url,
            'apply_url' => $applyUrl,
            'description' => $description,
            'language_requirement' => null,
            'education_requirement' => $education,
            'country' => 'DE',
            'posted_at' => null,
            'category' => $this->nonEmptyString($angebot['abschlussbezeichnung'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function jobsListUrl(array $row, string $portal, string $externalId): ?string
    {
        $externeUrl = $this->nonEmptyString($row['externeUrl'] ?? null);

        if ($externeUrl !== null) {
            return $externeUrl;
        }

        $hashId = $this->nonEmptyString($row['hashId'] ?? null);

        if ($hashId !== null) {
            return $portal.'/jobsuche/jobdetail/'.rawurlencode($hashId);
        }

        // Live v6 often omits hashId/externeUrl; keep a stable unique portal URL.
        return $portal.'/jobsuche/stelle/'.rawurlencode($externalId);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function jobsListCity(array $row): ?string
    {
        $lokationen = $row['stellenlokationen'] ?? null;

        if (is_array($lokationen) && $lokationen !== []) {
            $first = $lokationen[0] ?? null;

            if (is_array($first)) {
                $adresse = is_array($first['adresse'] ?? null) ? $first['adresse'] : $first;
                $city = $this->formatCity($adresse['plz'] ?? null, $adresse['ort'] ?? null);

                if ($city !== null) {
                    return $city;
                }
            }
        }

        $ort = is_array($row['arbeitsort'] ?? null) ? $row['arbeitsort'] : [];

        return $this->formatCity($ort['plz'] ?? null, $ort['ort'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function jobsDetailCity(array $json): ?string
    {
        $lokationen = $json['stellenlokationen'] ?? null;

        if (is_array($lokationen) && $lokationen !== []) {
            $first = $lokationen[0] ?? null;

            if (is_array($first)) {
                $adresse = is_array($first['adresse'] ?? null) ? $first['adresse'] : $first;
                $city = $this->formatCity($adresse['plz'] ?? null, $adresse['ort'] ?? null);

                if ($city !== null) {
                    return $city;
                }
            }
        }

        $orte = $json['arbeitsorte'] ?? null;

        if (! is_array($orte) || $orte === []) {
            return null;
        }

        $first = $orte[0] ?? null;

        if (! is_array($first)) {
            return null;
        }

        return $this->formatCity($first['plz'] ?? null, $first['ort'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function jobsPostedAtFromZeitraum(array $json): ?string
    {
        $zeitraum = $json['veroeffentlichungszeitraum'] ?? null;

        if (! is_array($zeitraum)) {
            return null;
        }

        return $this->nonEmptyString($zeitraum['von'] ?? null);
    }

    /**
     * Live Ausbildung nests provider under angebot; older fixtures keep it at root.
     *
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

    /**
     * @param  array<string, mixed>  $container
     * @param  array<string, mixed>  $anbieter
     */
    private function ausbildungCity(array $container, array $anbieter): ?string
    {
        $adresse = is_array($anbieter['adresse'] ?? null) ? $anbieter['adresse'] : [];
        $ortStrasse = is_array($adresse['ortStrasse'] ?? null) ? $adresse['ortStrasse'] : [];
        $city = $this->formatCity($ortStrasse['plz'] ?? null, $ortStrasse['name'] ?? null);

        if ($city !== null) {
            return $city;
        }

        $rootAdresse = is_array($container['adresse'] ?? null) ? $container['adresse'] : [];
        $rootOrt = is_array($rootAdresse['ortStrasse'] ?? null) ? $rootAdresse['ortStrasse'] : [];

        return $this->formatCity($rootOrt['plz'] ?? null, $rootOrt['name'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $angebot
     */
    private function extractAusbildungEducation(array $angebot): ?string
    {
        $zugang = $this->nonEmptyString($angebot['zugang'] ?? null);

        if ($zugang === null) {
            return null;
        }

        if (preg_match('/Schulabschluss[^\n.]*/iu', $zugang, $matches) === 1) {
            return trim($matches[0]);
        }

        if (stripos($zugang, 'schul') !== false || stripos($zugang, 'abschluss') !== false) {
            return $zugang;
        }

        return null;
    }

    private function formatCity(mixed $plz, mixed $ort): ?string
    {
        $ortText = $this->nonEmptyString(is_scalar($ort) ? (string) $ort : null);
        $plzText = $this->nonEmptyString(is_scalar($plz) ? (string) $plz : null);

        if ($ortText === null && $plzText === null) {
            return null;
        }

        if ($plzText !== null && $ortText !== null) {
            return $plzText.' '.$ortText;
        }

        return $ortText ?? $plzText;
    }

    private function portalBaseUrl(): string
    {
        return rtrim((string) config(
            'joinera.sites.adapters.arbeitsagentur_de.portal_base_url',
            'https://www.arbeitsagentur.de',
        ), '/');
    }

    /**
     * Decode JSON object; unwrap a one-element list root (seen on some live detail responses).
     *
     * @return array<string, mixed>
     */
    private function decodeJsonObject(string $body): array
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RuntimeException('Arbeitsagentur.de response is not valid JSON: '.$e->getMessage(), 0, $e);
        }

        if (! is_array($decoded)) {
            throw new RuntimeException('Arbeitsagentur.de JSON root must be an object.');
        }

        if (array_is_list($decoded)) {
            if (count($decoded) === 1 && is_array($decoded[0])) {
                return $decoded[0];
            }

            throw new RuntimeException('Arbeitsagentur.de JSON root must be an object.');
        }

        return $decoded;
    }

    private function nonEmptyString(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text !== '' ? $text : null;
    }

    private function firstExternalHttpUrlInText(?string $html): ?string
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
}
