<?php

namespace App\Services\Azubiyo;

use App\Contracts\AzubiyoHttpClient;
use App\Contracts\SiteIntakeAdapter;
use App\Exceptions\ListingDroppedException;
use App\Services\ProbeCompanyApplyUrl;
use App\Support\ApplyUrlPreference;
use App\Support\IntakeSearchUrlBuilder;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use RuntimeException;

/**
 * Source key MUST be exactly `azubiyo` when registering / upserting.
 *
 * List selectors (live-aligned): div.job-offer-teaser,
 * a[href*="/stellenanzeigen/"], span.h3 (title), span.text-secondary (company),
 * last ul.list-unstyled li for city (PLZ + Ort).
 *
 * Detail: application/ld+json JobPosting; Schulabschluss: … fallback;
 * a[Bewerb…] with href containing bewerben for apply_url.
 * Board /stellenanzeigen/…/bewerben/ is an exit interstitial (“Du verlässt
 * jetzt Azubiyo…”) — intake fetches it and stores the off-board company URL
 * from setApplication / “hier” link (not the board exit URL).
 * external_id = trailing token after last `_` on
 * /stellenanzeigen/{slug}_{id}/ (never JobPosting identifier / Ausbildung.de UUID).
 *
 * Keyword crawl: IndustryTaxonomy Suchbegriffe via ?q= on search_url base.
 * Pagination: /stellenmarkt/{n}/?q=term (page 1 = /stellenmarkt/?q=term).
 * Hard cap: max_pages per keyword (default 20) so older still-open ads beyond
 * the first few pages are ingested. Stops a keyword on empty page or zero new
 * ids within that keyword (page replay). Cross-keyword overlap must not abort
 * deeper pages of later terms. Bare stellenmarkt/ is never the crawl target.
 * List teasers show start dates (not post dates) — lookback is enforced at
 * detail upsert via JOINERA_INTAKE_LOOKBACK_DAYS.
 */
class AzubiyoIntakeAdapter implements SiteIntakeAdapter
{
    private const EXTERNAL_ID_PATTERN = '#/stellenanzeigen/[^/]+_([a-z0-9]+)/?$#i';

    private readonly AzubiyoExternalApplyResolver $externalApplyResolver;

    public function __construct(
        private readonly AzubiyoHttpClient $http,
        ?AzubiyoExternalApplyResolver $externalApplyResolver = null,
    ) {
        $this->externalApplyResolver = $externalApplyResolver ?? new AzubiyoExternalApplyResolver($http);
    }

    /**
     * @return array<string, mixed>
     */
    public function search(): array
    {
        $maxPages = max(1, (int) config('joinera.sites.adapters.azubiyo.max_pages', 20));
        $base = (string) config(
            'joinera.sites.adapters.azubiyo.search_url',
            'https://www.azubiyo.de/stellenmarkt/',
        );
        // Keep parsed cards only — storing every page HTML OOMs deep crawls.
        $items = [];
        $seenIds = [];

        foreach (IntakeSearchUrlBuilder::terms() as $term) {
            $keywordSeenIds = [];

            for ($page = 1; $page <= $maxPages; $page++) {
                $url = IntakeSearchUrlBuilder::azubiyoSearchUrl($base, $term, $page);
                $body = $this->http->get($url);
                $pageItems = $this->parseBodyItems($body);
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

                    if (! isset($seenIds[$id])) {
                        $seenIds[$id] = true;
                        $items[] = $item;
                    }
                }

                if ($newCount === 0) {
                    break;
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

        $bodies = [];

        if (isset($searchResult['pages']) && is_array($searchResult['pages'])) {
            foreach ($searchResult['pages'] as $page) {
                if (is_array($page) && is_string($page['body'] ?? null)) {
                    $bodies[] = $page['body'];
                }
            }
        } elseif (is_string($searchResult['body'] ?? null) && $searchResult['body'] !== '') {
            $bodies[] = $searchResult['body'];
        }

        $items = [];
        $seenIds = [];

        foreach ($bodies as $body) {
            foreach ($this->parseBodyItems($body) as $item) {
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

    /**
     * @param  array<string, mixed>  $listItem
     * @return array<string, mixed>
     */
    public function parseDetail(array $listItem): array
    {
        $url = trim((string) ($listItem['url'] ?? ''));

        if ($url === '') {
            throw new RuntimeException('Azubiyo list item is missing url for parseDetail.');
        }

        $html = $this->http->get($url);

        if ($this->isExpiredDetailHtml($html, $listItem)) {
            throw new ListingDroppedException('Azubiyo listing is no longer available.');
        }

        $jobPosting = $this->extractJobPosting($html);
        [$dom, $xpath] = $this->loadDom($html);

        $title = $this->nonEmptyString($jobPosting['title'] ?? null)
            ?? $this->nonEmptyString($listItem['title'] ?? null)
            ?? $this->firstText($xpath, $dom, '//h1');

        $company = $this->nonEmptyString(data_get($jobPosting, 'hiringOrganization.name'))
            ?? $this->firstText($xpath, $dom, '//*[@data-azy-company]')
            ?? $this->nonEmptyString($listItem['company'] ?? null);

        $city = $this->extractDetailCity($jobPosting, $xpath, $dom)
            ?? $this->nonEmptyString($listItem['city'] ?? null);

        $country = $this->normalizeCountry($this->jobLocationCountry($jobPosting)) ?? 'DE';

        $description = $this->nonEmptyString($jobPosting['description'] ?? null)
            ?? $this->firstText($xpath, $dom, '//*[@data-azy-description]');

        $education = $this->extractEducationRequirement($jobPosting, $xpath, $dom);
        $rawApplyUrl = $this->extractApplyUrl($xpath, $dom, $url);

        if ($rawApplyUrl === null) {
            $rawApplyUrl = $this->externalApplyResolver->boardBewerbenExitUrl($url);
        }

        $applyUrl = $this->externalApplyResolver->resolve($rawApplyUrl);

        // Final company apply_url already 404/410 → never enter listings as applyable.
        if (
            is_string($applyUrl)
            && ApplyUrlPreference::applyTarget('azubiyo', $applyUrl) === 'company'
            && app(ProbeCompanyApplyUrl::class)->isDead($applyUrl)
        ) {
            throw new ListingDroppedException('Company apply URL is not found (404/410).');
        }

        $postedAt = $this->nonEmptyString($jobPosting['datePosted'] ?? null)
            ?? $this->firstAttribute($xpath, $dom, '//*[@data-azy-posted-at]', 'data-azy-posted-at');
        $externalId = $this->resolveExternalId($listItem, $url);

        return [
            'external_id' => $externalId,
            'kind' => $this->nonEmptyString($listItem['kind'] ?? null) ?? 'ausbildung',
            'title' => $title,
            'company' => $company,
            'city' => $city,
            'url' => $url,
            'apply_url' => $applyUrl,
            'description' => $description,
            'language_requirement' => null,
            'education_requirement' => $education,
            'country' => $country,
            'posted_at' => $postedAt,
            'category' => null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseBodyItems(string $body): array
    {
        if ($body === '') {
            return [];
        }

        $dom = new DOMDocument;
        @$dom->loadHTML($body, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        $cards = $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " job-offer-teaser ")]');

        if ($cards === false) {
            return [];
        }

        $baseUrl = $this->baseUrl();
        $items = [];

        foreach ($cards as $card) {
            if (! $card instanceof DOMElement) {
                continue;
            }

            $item = $this->parseCard($card, $xpath, $baseUrl);

            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseCard(DOMElement $card, DOMXPath $xpath, string $baseUrl): ?array
    {
        $href = $this->firstAttribute(
            $xpath,
            $card,
            './/a[contains(@href, "/stellenanzeigen/")]',
            'href',
        );

        if ($href === null || $href === '') {
            return null;
        }

        $url = $this->absolutizeUrl($href, $baseUrl);
        $path = parse_url($url, PHP_URL_PATH) ?: '';

        if (preg_match(self::EXTERNAL_ID_PATTERN, $path, $matches) !== 1) {
            return null;
        }

        $externalId = strtolower($matches[1]);
        $title = $this->firstText($xpath, $card, './/span[contains(concat(" ", normalize-space(@class), " "), " h3 ")]');
        $company = $this->firstText($xpath, $card, './/span[contains(concat(" ", normalize-space(@class), " "), " text-secondary ")]');
        $city = $this->extractListCity($xpath, $card);

        return [
            'external_id' => $externalId,
            'url' => $url,
            'title' => $title,
            'company' => $company,
            'city' => $city,
            'kind' => 'ausbildung',
        ];
    }

    private function extractListCity(DOMXPath $xpath, DOMNode $card): ?string
    {
        $nodes = $xpath->query('.//ul[contains(concat(" ", normalize-space(@class), " "), " list-unstyled ")]//li', $card);

        if ($nodes === false || $nodes->length === 0) {
            return null;
        }

        for ($i = $nodes->length - 1; $i >= 0; $i--) {
            $text = trim(preg_replace('/\s+/u', ' ', $nodes->item($i)?->textContent ?? '') ?? '');

            if ($text === '') {
                continue;
            }

            if (preg_match('/^\d{2}\.\d{2}\.\d{4}$/', $text) === 1) {
                continue;
            }

            return $text;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractJobPosting(string $html): array
    {
        $dom = new DOMDocument;
        @$dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $scripts = $dom->getElementsByTagName('script');

        foreach ($scripts as $script) {
            if (! $script instanceof DOMElement) {
                continue;
            }

            if (strtolower($script->getAttribute('type')) !== 'application/ld+json') {
                continue;
            }

            $decoded = json_decode(trim($script->textContent), true);

            if (! is_array($decoded)) {
                continue;
            }

            $candidates = array_is_list($decoded) ? $decoded : [$decoded];

            foreach ($candidates as $candidate) {
                if (is_array($candidate) && ($candidate['@type'] ?? null) === 'JobPosting') {
                    return $candidate;
                }
            }
        }

        return [];
    }

    /**
     * @return array{0: DOMDocument, 1: DOMXPath}
     */
    private function loadDom(string $html): array
    {
        $dom = new DOMDocument;
        @$dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return [$dom, new DOMXPath($dom)];
    }

    /**
     * @param  array<string, mixed>  $jobPosting
     */
    private function extractDetailCity(array $jobPosting, DOMXPath $xpath, DOMDocument $dom): ?string
    {
        $address = $this->jobLocationAddress($jobPosting);
        $locality = $this->nonEmptyString(data_get($address, 'addressLocality'));
        $postal = $this->nonEmptyString(data_get($address, 'postalCode'));

        if ($locality !== null) {
            // Prefer first locality token when live JSON lists multiple cities.
            $primary = trim(explode(',', $locality, 2)[0]);
            if ($postal !== null) {
                return $postal.' '.$primary;
            }

            return $primary !== '' ? $primary : $locality;
        }

        $fromDom = $this->firstText($xpath, $dom, '//*[@data-azy-city]');

        if ($fromDom === null) {
            return null;
        }

        return trim(preg_replace('/,\s*Deutschland$/iu', '', $fromDom) ?? $fromDom) ?: null;
    }

    /**
     * @param  array<string, mixed>  $jobPosting
     * @return array<string, mixed>|null
     */
    private function jobLocationAddress(array $jobPosting): ?array
    {
        $location = $jobPosting['jobLocation'] ?? null;

        if (is_array($location) && array_is_list($location)) {
            $location = $location[0] ?? null;
        }

        if (! is_array($location)) {
            return null;
        }

        $address = $location['address'] ?? null;

        return is_array($address) ? $address : null;
    }

    /**
     * @param  array<string, mixed>  $jobPosting
     */
    private function jobLocationCountry(array $jobPosting): mixed
    {
        $address = $this->jobLocationAddress($jobPosting);

        if ($address === null) {
            return null;
        }

        return $address['addressCountry']['name']
            ?? $address['addressCountry']
            ?? null;
    }

    /**
     * @param  array<string, mixed>  $jobPosting
     */
    private function extractEducationRequirement(array $jobPosting, DOMXPath $xpath, DOMDocument $dom): ?string
    {
        $fromJson = $jobPosting['educationRequirements'] ?? null;

        if (is_string($fromJson) && trim($fromJson) !== '') {
            return trim($fromJson);
        }

        if (is_array($fromJson)) {
            $nested = $fromJson['credentialCategory']
                ?? $fromJson['name']
                ?? $fromJson['@value']
                ?? null;

            if (is_string($nested) && trim($nested) !== '') {
                return trim($nested);
            }
        }

        $bodyText = trim(preg_replace('/\s+/u', ' ', $dom->textContent ?? '') ?? '');

        if (preg_match('/Schulabschluss:\s*([^.;,\n]+)/iu', $bodyText, $matches) === 1) {
            $value = trim($matches[1]);

            return $value !== '' ? $value : null;
        }

        return null;
    }

    /**
     * Azubiyo keeps expired postings reachable with “nicht mehr verfügbar”
     * copy while /bewerben/ still embeds a dead company URL.
     */
    /**
     * Azubiyo search/detail page can include a generic "not available" fallback
     * banner while still rendering a live selected job in the right detail pane.
     *
     * @param  array<string, mixed>  $listItem
     */
    private function isExpiredDetailHtml(string $html, array $listItem): bool
    {
        if ($html === '') {
            return false;
        }

        $hasUnavailableCopy = preg_match(
            '/(?:aufgerufene\s+)?Stelle(?:nanzeige)?\s+ist\s+leider\s+nicht(?:\s+oder\s+nicht\s+mehr|\s+mehr)\s+verf/iu',
            $html,
        ) === 1;

        if (! $hasUnavailableCopy) {
            return false;
        }

        $externalId = strtolower(trim((string) ($listItem['external_id'] ?? '')));

        if ($externalId !== '') {
            $upper = strtoupper($externalId);

            if (str_contains($html, "setJobChiffre('{$upper}')")) {
                return false;
            }

            if (preg_match('#/stellenanzeigen/'.preg_quote($upper, '#').'/bewerben/#', $html) === 1) {
                return false;
            }
        }

        return true;
    }

    private function extractApplyUrl(DOMXPath $xpath, DOMDocument $dom, string $listingUrl): ?string
    {
        $anchors = $xpath->query('//a[contains(translate(@href, "BEWERBEN", "bewerben"), "bewerben")]');

        if ($anchors === false) {
            return null;
        }

        $candidates = [];

        foreach ($anchors as $anchor) {
            if (! $anchor instanceof DOMElement) {
                continue;
            }

            $href = trim($anchor->getAttribute('href'));

            if ($href === '') {
                continue;
            }

            $applyUrl = $this->absolutizeUrl($href, $this->baseUrl());

            if ($applyUrl === $listingUrl) {
                continue;
            }

            $candidates[] = $applyUrl;
        }

        return ApplyUrlPreference::preferApplyUrl('azubiyo', ...$candidates);
    }

    /**
     * @param  array<string, mixed>  $listItem
     */
    private function resolveExternalId(array $listItem, string $url): ?string
    {
        $fromList = $this->nonEmptyString($listItem['external_id'] ?? null);

        if ($fromList !== null) {
            return strtolower($fromList);
        }

        $path = parse_url($url, PHP_URL_PATH) ?: '';

        if (preg_match(self::EXTERNAL_ID_PATTERN, $path, $matches) === 1) {
            return strtolower($matches[1]);
        }

        return null;
    }

    private function normalizeCountry(mixed $country): ?string
    {
        if (is_array($country)) {
            $country = $country['name'] ?? $country['@value'] ?? null;
        }

        if (! is_string($country) || trim($country) === '') {
            return null;
        }

        $trimmed = strtoupper(trim($country));

        if ($trimmed === 'DEUTSCHLAND' || $trimmed === 'GERMANY') {
            return 'DE';
        }

        return $trimmed;
    }

    private function nonEmptyString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function baseUrl(): string
    {
        return rtrim((string) config(
            'joinera.sites.adapters.azubiyo.base_url',
            'https://www.azubiyo.de',
        ), '/');
    }

    private function firstAttribute(DOMXPath $xpath, DOMNode $context, string $query, string $attribute): ?string
    {
        $nodes = $xpath->query($query, $context);

        if ($nodes === false || $nodes->length === 0) {
            return null;
        }

        $node = $nodes->item(0);

        if (! $node instanceof DOMElement) {
            return null;
        }

        $value = $node->getAttribute($attribute);

        return $value !== '' ? $value : null;
    }

    private function firstText(DOMXPath $xpath, DOMNode $context, string $query): ?string
    {
        $nodes = $xpath->query($query, $context);

        if ($nodes === false || $nodes->length === 0) {
            return null;
        }

        $text = trim(preg_replace('/\s+/u', ' ', $nodes->item(0)?->textContent ?? '') ?? '');

        return $text !== '' ? $text : null;
    }

    private function absolutizeUrl(string $href, string $baseUrl): string
    {
        if (preg_match('#^https?://#i', $href) === 1) {
            return $href;
        }

        if (str_starts_with($href, '//')) {
            return 'https:'.$href;
        }

        return $baseUrl.'/'.ltrim($href, '/');
    }
}
