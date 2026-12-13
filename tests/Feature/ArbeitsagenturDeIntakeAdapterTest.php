<?php

namespace Tests\Feature;

use App\Enums\IntakeRunSiteStatus;
use App\Models\IntakeRun;
use App\Models\IntakeRunSite;
use App\Models\Listing;
use App\Services\ArbeitsagenturDe\ArbeitsagenturDeIntakeAdapter;
use App\Services\ArbeitsagenturDe\FakeArbeitsagenturDeHttpClient;
use App\Services\AusbildungDe\AusbildungDeIntakeAdapter;
use App\Services\Azubiyo\AzubiyoIntakeAdapter;
use App\Services\SiteIntakeAdapterRegistry;
use App\Services\ThrowingSiteIntakeAdapter;
use App\Services\UpsertListing;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ArbeitsagenturDeIntakeAdapterTest extends TestCase
{
    use RefreshDatabase;

    public function test_fake_http_client_returns_jobs_and_ausbildung_search_fixtures(): void
    {
        $fake = new FakeArbeitsagenturDeHttpClient;

        $jobs = $fake->get(
            'https://rest.arbeitsagentur.de/jobboerse/jobsuche-service/pc/v6/jobs?angebotsart=1&page=1&size=25',
        );
        $ausbildung = $fake->get(
            'https://rest.arbeitsagentur.de/infosysbub/absuche/pc/v1/ausbildungsangebot?sty=0&page=0&size=20',
        );

        $this->assertStringContainsString('jobs_search', $jobs);
        $this->assertStringContainsString('10000-1184867112-S', $jobs);
        $this->assertStringContainsString('ausbildung_search', $ausbildung);
        $this->assertStringContainsString('"id": 17885', $ausbildung);
    }

    public function test_fake_http_client_returns_detail_fixtures(): void
    {
        $fake = new FakeArbeitsagenturDeHttpClient;

        $jobsDetail = $fake->get(
            'https://rest.arbeitsagentur.de/jobboerse/jobsuche-service/pc/v4/jobdetails/'.rawurlencode(base64_encode('10000-1184867112-S')),
        );
        $ausbildungDetail = $fake->get(
            'https://rest.arbeitsagentur.de/infosysbub/absuche/pc/v1/ausbildungsangebot/17885',
        );

        $this->assertStringContainsString('jobs_detail', $jobsDetail);
        $this->assertStringContainsString('stellenangebotsTitel', $jobsDetail);
        $this->assertStringContainsString('ausbildung_detail', $ausbildungDetail);
        $this->assertStringContainsString('Musteranbieter', $ausbildungDetail);
    }

    public function test_adapter_is_instantiable_and_search_uses_fake_fixture(): void
    {
        config([
            'joinera.sites.intake_search_terms' => ['mfa'],
            'joinera.sites.adapters.arbeitsagentur_de.max_pages' => 1,
        ]);

        $fake = new FakeArbeitsagenturDeHttpClient;
        $adapter = new ArbeitsagenturDeIntakeAdapter($fake);

        $result = $adapter->search();

        $this->assertArrayHasKey('body', $result);
        $this->assertArrayHasKey('pages', $result);
        $this->assertCount(2, $result['pages']);
        $this->assertSame('jobs', $result['pages'][0]['channel']);
        $this->assertSame('ausbildung', $result['pages'][1]['channel']);
        $this->assertStringContainsString('jobs_search', $result['body']);
    }

    public function test_parse_list_from_fixture_yields_stable_external_ids_urls_and_kinds(): void
    {
        config(['joinera.sites.adapters.arbeitsagentur_de.max_pages' => 1]);

        $fake = new FakeArbeitsagenturDeHttpClient;
        $adapter = new ArbeitsagenturDeIntakeAdapter($fake);

        $items = $adapter->parseList($adapter->search());

        // jobs: 2 valid + 1 broken; ausbildung: 2 valid + 1 broken → 4
        $this->assertCount(4, $items);

        $jobs = array_values(array_filter($items, fn (array $i): bool => ($i['kind'] ?? null) === 'job'));
        $ausbildung = array_values(array_filter($items, fn (array $i): bool => ($i['kind'] ?? null) === 'ausbildung'));

        $this->assertCount(2, $jobs);
        $this->assertCount(2, $ausbildung);

        foreach ($items as $item) {
            $this->assertNotSame('', $item['external_id'] ?? '');
            $this->assertStringStartsWith('https://www.arbeitsagentur.de/', $item['url'] ?? '');
            $this->assertContains($item['kind'], ['job', 'ausbildung']);
            $this->assertNotSame('', $item['title'] ?? '');
            $this->assertNotSame('', $item['company'] ?? '');
            $this->assertNotSame('', $item['city'] ?? '');
        }

        $jobIds = array_column($jobs, 'external_id');
        $this->assertContains('10000-1184867112-S', $jobIds);
        $this->assertContains('10000-1183999289-S', $jobIds);
        $this->assertStringContainsString('/jobsuche/jobdetail/', $jobs[0]['url']);

        $ausbildungIds = array_column($ausbildung, 'external_id');
        $this->assertContains('17885', $ausbildungIds);
        $this->assertContains('17886', $ausbildungIds);
        $this->assertStringContainsString('/ausbildungssuche/ausbildungsangebot/', $ausbildung[0]['url']);
        $this->assertSame('67071 Ludwigshafen am Rhein', $ausbildung[0]['city']);
    }

    public function test_parse_list_unions_unique_external_ids_across_pages(): void
    {
        config([
            'joinera.sites.intake_search_terms' => ['mfa'],
            'joinera.sites.adapters.arbeitsagentur_de.max_pages' => 5,
        ]);

        $fake = new FakeArbeitsagenturDeHttpClient;
        $adapter = new ArbeitsagenturDeIntakeAdapter($fake);

        $search = $adapter->search();
        $items = $adapter->parseList($search);

        // jobs pages 1+2 then empty; ausbildung pages 1+2 then empty → 4 pages; 4+4 items
        $this->assertCount(4, $search['pages']);
        $this->assertCount(8, $items);

        $externalIds = array_column($items, 'external_id');
        $this->assertSame($externalIds, array_values(array_unique($externalIds)));
        $this->assertContains('10000-1184867112-S', $externalIds);
        $this->assertContains('10001-1002716922-S', $externalIds);
        $this->assertContains('17885', $externalIds);
        $this->assertContains('19001', $externalIds);
    }

    public function test_search_stops_early_when_later_pages_add_no_new_ids(): void
    {
        config([
            'joinera.sites.intake_search_terms' => ['mfa'],
            'joinera.sites.adapters.arbeitsagentur_de.max_pages' => 5,
        ]);

        $fake = (new FakeArbeitsagenturDeHttpClient)->withPathOverrides([
            'page=2' => 'jobs_search_page_1.json',
            'page=3' => 'jobs_search_page_1.json',
            'page=4' => 'jobs_search_page_1.json',
            'page=5' => 'jobs_search_page_1.json',
            'page=1&size=20' => 'ausbildung_search_page_1.json',
            'page=2&size=20' => 'ausbildung_search_page_1.json',
            'page=3&size=20' => 'ausbildung_search_page_1.json',
            'page=4&size=20' => 'ausbildung_search_page_1.json',
        ]);
        $adapter = new ArbeitsagenturDeIntakeAdapter($fake);

        $search = $adapter->search();

        // First keyword keeps page1 per channel; duplicate page2 is not kept.
        $this->assertCount(2, $search['pages']);
        $this->assertGreaterThanOrEqual(2, count($fake->requestedUrls));
        $this->assertCount(4, $adapter->parseList($search));
        $this->assertTrue(
            collect($fake->requestedUrls)->contains(fn (string $url): bool => str_contains($url, 'was=')),
        );
    }

    public function test_parse_detail_jobs_from_fixture_returns_upsert_payload(): void
    {
        config(['joinera.sites.adapters.arbeitsagentur_de.max_pages' => 1]);

        $fake = new FakeArbeitsagenturDeHttpClient;
        $adapter = new ArbeitsagenturDeIntakeAdapter($fake);

        $items = $adapter->parseList($adapter->search());
        $job = collect($items)->firstWhere('kind', 'job');
        $this->assertNotNull($job);

        $detail = $adapter->parseDetail($job);

        $this->assertSame($job['external_id'], $detail['external_id']);
        $this->assertSame('10000-1184867112-S', $detail['external_id']);
        $this->assertSame('job', $detail['kind']);
        $this->assertNotSame('', $detail['title'] ?? '');
        $this->assertNotSame('', $detail['company'] ?? '');
        $this->assertNotSame('', $detail['city'] ?? '');
        $this->assertSame($job['url'], $detail['url']);
        $this->assertStringStartsWith('https://', $detail['apply_url'] ?? '');
        $this->assertNotSame('', $detail['description'] ?? '');
        $this->assertNull($detail['language_requirement']);
        $this->assertNull($detail['education_requirement']);
        $this->assertSame('DE', $detail['country']);
        $this->assertSame('2021-07-25', $detail['posted_at']);
        $this->assertSame('Elektrotechnik', $detail['category']);
        $this->assertArrayNotHasKey('user_id', $detail);
        $this->assertArrayNotHasKey('site_identity_id', $detail);
    }

    public function test_parse_detail_jobs_prefers_externe_url_over_board_allianzpartner(): void
    {
        $externalId = '10000-1184867112-S';
        $fake = (new FakeArbeitsagenturDeHttpClient)->withPathOverrides([
            rawurlencode(base64_encode($externalId)) => 'jobs_detail_with_externe_url.json',
        ]);
        $adapter = new ArbeitsagenturDeIntakeAdapter($fake);

        $detail = $adapter->parseDetail([
            'external_id' => $externalId,
            'url' => 'https://www.arbeitsagentur.de/jobsuche/jobdetail/'.$externalId,
            'title' => 'Elektroinstallateur/in',
            'company' => 'Gröger & Oltermann',
            'city' => 'Berlin',
            'kind' => 'job',
        ]);

        $this->assertSame(
            'https://www.arbeitsagentur.de/jobsuche/jobdetail/'.$externalId,
            $detail['url'],
        );
        $this->assertSame(
            'https://karriere.groeger-oltermann.example.test/stellen/elektro/apply',
            $detail['apply_url'],
        );
        $this->assertStringNotContainsString('arbeitsagentur.de', (string) $detail['apply_url']);
    }

    public function test_parse_detail_ausbildung_from_fixture_returns_upsert_payload(): void
    {
        config(['joinera.sites.adapters.arbeitsagentur_de.max_pages' => 1]);

        $fake = new FakeArbeitsagenturDeHttpClient;
        $adapter = new ArbeitsagenturDeIntakeAdapter($fake);

        $items = $adapter->parseList($adapter->search());
        $row = collect($items)->firstWhere('external_id', '17885');
        $this->assertNotNull($row);

        $detail = $adapter->parseDetail($row);

        $this->assertSame('17885', $detail['external_id']);
        $this->assertSame('ausbildung', $detail['kind']);
        $this->assertStringContainsString('Pflegefachkraft', $detail['title'] ?? '');
        $this->assertSame('Musteranbieter', $detail['company']);
        $this->assertSame('67071 Ludwigshafen am Rhein', $detail['city']);
        $this->assertSame($row['url'], $detail['url']);
        $this->assertSame('https://www.anbieterhomepage.de/karriere/bewerbung', $detail['apply_url']);
        $this->assertNotSame('', $detail['description'] ?? '');
        $this->assertNotNull($detail['education_requirement']);
        $this->assertSame('DE', $detail['country']);
        $this->assertArrayNotHasKey('session_id', $detail);
    }

    public function test_parse_detail_ausbildung_downgrades_homepage_only_apply_url_to_null(): void
    {
        $fake = (new FakeArbeitsagenturDeHttpClient)->withPathOverrides([
            '/ausbildungsangebot/17885' => 'ausbildung_detail_homepage_only.json',
        ]);
        $adapter = new ArbeitsagenturDeIntakeAdapter($fake);

        $detail = $adapter->parseDetail([
            'external_id' => '17885',
            'url' => 'https://www.arbeitsagentur.de/ausbildungssuche/ausbildungsangebot/17885',
            'title' => 'Physiotherapeut/in',
            'company' => 'Musteranbieter',
            'city' => '67071 Ludwigshafen am Rhein',
            'kind' => 'ausbildung',
        ]);

        $this->assertNull($detail['apply_url']);
    }

    public function test_upsert_drops_when_apply_url_is_homepage_only(): void
    {
        $fake = (new FakeArbeitsagenturDeHttpClient)->withPathOverrides([
            '/ausbildungsangebot/17885' => 'ausbildung_detail_homepage_only.json',
        ]);
        $adapter = new ArbeitsagenturDeIntakeAdapter($fake);

        $detail = $adapter->parseDetail([
            'external_id' => '17885',
            'url' => 'https://www.arbeitsagentur.de/ausbildungssuche/ausbildungsangebot/17885',
            'title' => 'Physiotherapeut/in',
            'company' => 'Musteranbieter',
            'city' => '67071 Ludwigshafen am Rhein',
            'kind' => 'ausbildung',
        ]);

        $this->assertNull($detail['apply_url']);

        $this->expectException(\App\Exceptions\ListingDroppedException::class);
        $this->expectExceptionMessage('no usable company apply URL');

        $this->app->make(UpsertListing::class)->handle('arbeitsagentur.de', $detail);
    }

    public function test_parse_detail_education_requirement_null_when_absent(): void
    {
        $fake = (new FakeArbeitsagenturDeHttpClient)->withPathOverrides([
            '/ausbildungsangebot/17886' => 'ausbildung_detail_without_education.json',
        ]);
        $adapter = new ArbeitsagenturDeIntakeAdapter($fake);

        $detail = $adapter->parseDetail([
            'external_id' => '17886',
            'url' => 'https://www.arbeitsagentur.de/ausbildungssuche/ausbildungsangebot/17886',
            'title' => 'Fachinformatiker/in für Anwendungsentwicklung',
            'company' => 'Tech Ausbildung Berlin',
            'city' => '10115 Berlin',
            'kind' => 'ausbildung',
        ]);

        $this->assertNull($detail['education_requirement']);
        $this->assertSame('DE', $detail['country']);
        $this->assertSame('17886', $detail['external_id']);
    }

    public function test_parse_detail_then_upsert_creates_once_and_dedupes_by_external_id(): void
    {
        Event::fake();
        config(['joinera.sites.adapters.arbeitsagentur_de.max_pages' => 1]);

        $fake = new FakeArbeitsagenturDeHttpClient;
        $adapter = new ArbeitsagenturDeIntakeAdapter($fake);
        $upsert = $this->app->make(UpsertListing::class);

        $items = $adapter->parseList($adapter->search());
        $job = collect($items)->firstWhere('kind', 'job');
        $detail = $adapter->parseDetail($job);

        $first = $upsert->handle('arbeitsagentur.de', $detail);
        $this->assertNotNull($first);
        $this->assertTrue($first['created']);

        $second = $upsert->handle('arbeitsagentur.de', $detail);
        $this->assertNotNull($second);
        $this->assertFalse($second['created']);
        $this->assertTrue($first['listing']->is($second['listing']));
        $this->assertSame(1, Listing::query()->where('source', 'arbeitsagentur.de')->count());
        $this->assertSame('DE', $first['listing']->country);
        $this->assertSame('job', $first['listing']->kind->value);
        $this->assertNotNull($first['listing']->apply_url);
        $this->assertNotNull($first['listing']->description);
    }

    public function test_parse_list_from_live_shape_fixtures_yields_title_company_city_url(): void
    {
        config(['joinera.sites.adapters.arbeitsagentur_de.max_pages' => 1]);

        $fake = (new FakeArbeitsagenturDeHttpClient)->withPathOverrides([
            '/pc/v6/jobs?' => 'jobs_search_live_shape.json',
            '/pc/v1/ausbildungsangebot?' => 'ausbildung_search_live_shape.json',
        ]);
        $adapter = new ArbeitsagenturDeIntakeAdapter($fake);

        $items = $adapter->parseList($adapter->search());

        $this->assertCount(2, $items);

        $job = collect($items)->firstWhere('kind', 'job');
        $ausbildung = collect($items)->firstWhere('kind', 'ausbildung');

        $this->assertNotNull($job);
        $this->assertSame('10001-1004008455-S', $job['external_id']);
        $this->assertStringContainsString('Medizinische Fachangestellte', $job['title'] ?? '');
        $this->assertSame('Joseph Costigan', $job['company']);
        $this->assertSame('74321 Bietigheim-Bissingen', $job['city']);
        $this->assertSame(
            'https://www.arbeitsagentur.de/jobsuche/stelle/10001-1004008455-S',
            $job['url'],
        );

        $this->assertNotNull($ausbildung);
        $this->assertSame('291681994', $ausbildung['external_id']);
        $this->assertStringContainsString('Florist', $ausbildung['title'] ?? '');
        $this->assertSame('Heinrich-Haus gGmbH Berufsbildungswerk', $ausbildung['company']);
        $this->assertSame('56566 Neuwied', $ausbildung['city']);
        $this->assertStringContainsString('/ausbildungssuche/ausbildungsangebot/291681994', $ausbildung['url']);
    }

    public function test_live_shape_parse_detail_then_upsert_creates_job_and_ausbildung(): void
    {
        Event::fake();
        config(['joinera.sites.adapters.arbeitsagentur_de.max_pages' => 1]);

        $fake = (new FakeArbeitsagenturDeHttpClient)->withPathOverrides([
            '/pc/v6/jobs?' => 'jobs_search_live_shape.json',
            '/pc/v1/ausbildungsangebot?' => 'ausbildung_search_live_shape.json',
            '/jobdetails/' => 'jobs_detail_live_shape.json',
            '/ausbildungsangebot/291681994' => 'ausbildung_detail_live_shape.json',
        ]);
        $adapter = new ArbeitsagenturDeIntakeAdapter($fake);
        $upsert = $this->app->make(UpsertListing::class);

        $items = $adapter->parseList($adapter->search());
        $this->assertCount(2, $items);

        foreach ($items as $item) {
            $detail = $adapter->parseDetail($item);
            $result = $upsert->handle('arbeitsagentur.de', $detail);

            $this->assertNotNull($result, $item['external_id']);
            $this->assertTrue($result['created'], $item['external_id']);
            $this->assertSame('arbeitsagentur.de', $result['listing']->source);
            $this->assertNotSame('', $result['listing']->title);
            $this->assertNotSame('', $result['listing']->company);
            $this->assertNotSame('', $result['listing']->city);
        }

        $this->assertSame(2, Listing::query()->where('source', 'arbeitsagentur.de')->count());
        $this->assertSame(1, Listing::query()->where('source', 'arbeitsagentur.de')->where('kind', 'job')->count());
        $this->assertSame(1, Listing::query()->where('source', 'arbeitsagentur.de')->where('kind', 'ausbildung')->count());

        $job = Listing::query()->where('source', 'arbeitsagentur.de')->where('kind', 'job')->first();
        $this->assertNotNull($job);
        $this->assertSame('10001-1004008455-S', $job->external_id);
        $this->assertSame('2026-11-12', $job->posted_at?->toDateString());
    }

    public function test_registry_registers_arbeitsagentur_de_with_peer_boards(): void
    {
        $registry = $this->app->make(SiteIntakeAdapterRegistry::class);

        $this->assertInstanceOf(
            AusbildungDeIntakeAdapter::class,
            $registry->get('ausbildung.de'),
        );
        $this->assertInstanceOf(
            AzubiyoIntakeAdapter::class,
            $registry->get('azubiyo'),
        );
        $this->assertInstanceOf(
            ArbeitsagenturDeIntakeAdapter::class,
            $registry->get('arbeitsagentur.de'),
        );
    }

    public function test_default_sites_v1_includes_arbeitsagentur_de(): void
    {
        $sites = config('joinera.sites.v1');

        $this->assertContains('ausbildung.de', $sites);
        $this->assertContains('azubiyo', $sites);
        $this->assertContains('arbeitsagentur.de', $sites);
    }

    public function test_intake_run_with_arbeitsagentur_de_creates_listings_via_fake_http(): void
    {
        Event::fake();

        config([
            'joinera.sites.v1' => ['arbeitsagentur.de'],
            'joinera.sites.adapters.arbeitsagentur_de.max_pages' => 1,
        ]);

        $this->artisan('intake:run')->assertSuccessful();

        $site = IntakeRunSite::query()->where('site', 'arbeitsagentur.de')->first();
        $this->assertNotNull($site);
        $this->assertSame(IntakeRunSiteStatus::Ok, $site->status);
        $this->assertGreaterThan(0, $site->listings_created);
        $this->assertSame(
            $site->listings_created,
            Listing::query()->where('source', 'arbeitsagentur.de')->count(),
        );
        $this->assertNotNull(IntakeRun::query()->first()?->finished_at);
        $this->assertGreaterThan(0, Listing::query()->where('source', 'arbeitsagentur.de')->where('kind', 'job')->count());
        $this->assertGreaterThan(0, Listing::query()->where('source', 'arbeitsagentur.de')->where('kind', 'ausbildung')->count());
    }

    public function test_intake_run_with_three_boards_creates_listings_from_each_source(): void
    {
        Event::fake();

        config([
            'joinera.sites.v1' => ['ausbildung.de', 'azubiyo', 'arbeitsagentur.de'],
            'joinera.sites.adapters.ausbildung_de.max_pages' => 1,
            'joinera.sites.adapters.azubiyo.max_pages' => 1,
            'joinera.sites.adapters.arbeitsagentur_de.max_pages' => 1,
        ]);

        $this->artisan('intake:run')->assertSuccessful();

        foreach (['ausbildung.de', 'azubiyo', 'arbeitsagentur.de'] as $source) {
            $site = IntakeRunSite::query()->where('site', $source)->first();
            $this->assertNotNull($site, $source);
            $this->assertSame(IntakeRunSiteStatus::Ok, $site->status, $source);
            $this->assertGreaterThan(0, Listing::query()->where('source', $source)->count(), $source);
        }
    }

    public function test_intake_run_one_board_throwing_still_completes_sibling_boards(): void
    {
        Event::fake();

        config([
            'joinera.sites.v1' => ['ausbildung.de', 'azubiyo', 'arbeitsagentur.de'],
            'joinera.sites.adapters.ausbildung_de.max_pages' => 1,
            'joinera.sites.adapters.azubiyo.max_pages' => 1,
            'joinera.sites.adapters.arbeitsagentur_de.max_pages' => 1,
        ]);

        $this->app->make(SiteIntakeAdapterRegistry::class)
            ->register('arbeitsagentur.de', new ThrowingSiteIntakeAdapter);

        $this->artisan('intake:run')->assertSuccessful();

        $aaSite = IntakeRunSite::query()->where('site', 'arbeitsagentur.de')->first();
        $this->assertNotNull($aaSite);
        $this->assertSame(IntakeRunSiteStatus::Failed, $aaSite->status);
        $this->assertNotEmpty($aaSite->error);
        $this->assertSame(0, $aaSite->listings_created);

        $ausbildungSite = IntakeRunSite::query()->where('site', 'ausbildung.de')->first();
        $azubiyoSite = IntakeRunSite::query()->where('site', 'azubiyo')->first();

        $this->assertNotNull($ausbildungSite);
        $this->assertSame(IntakeRunSiteStatus::Ok, $ausbildungSite->status);
        $this->assertGreaterThan(0, $ausbildungSite->listings_created);

        $this->assertNotNull($azubiyoSite);
        $this->assertSame(IntakeRunSiteStatus::Ok, $azubiyoSite->status);
        $this->assertGreaterThan(0, $azubiyoSite->listings_created);

        $this->assertNotNull(IntakeRun::query()->first()?->finished_at);
        $this->assertSame(0, Listing::query()->where('source', 'arbeitsagentur.de')->count());
    }

    public function test_intake_run_loops_three_sites_when_middle_throws(): void
    {
        Event::fake();

        config([
            'joinera.sites.v1' => ['ausbildung.de', 'arbeitsagentur.de', 'azubiyo'],
            'joinera.sites.adapters.ausbildung_de.max_pages' => 1,
            'joinera.sites.adapters.azubiyo.max_pages' => 1,
            'joinera.sites.adapters.arbeitsagentur_de.max_pages' => 1,
        ]);

        $this->app->make(SiteIntakeAdapterRegistry::class)
            ->register('arbeitsagentur.de', new ThrowingSiteIntakeAdapter);

        $this->artisan('intake:run')->assertSuccessful();

        $ausbildungSite = IntakeRunSite::query()->where('site', 'ausbildung.de')->first();
        $aaSite = IntakeRunSite::query()->where('site', 'arbeitsagentur.de')->first();
        $azubiyoSite = IntakeRunSite::query()->where('site', 'azubiyo')->first();

        $this->assertNotNull($ausbildungSite);
        $this->assertSame(IntakeRunSiteStatus::Ok, $ausbildungSite->status);
        $this->assertGreaterThan(0, $ausbildungSite->listings_created);

        $this->assertNotNull($aaSite);
        $this->assertSame(IntakeRunSiteStatus::Failed, $aaSite->status);
        $this->assertNotEmpty($aaSite->error);
        $this->assertSame(0, $aaSite->listings_created);

        $this->assertNotNull($azubiyoSite);
        $this->assertSame(IntakeRunSiteStatus::Ok, $azubiyoSite->status);
        $this->assertGreaterThan(0, $azubiyoSite->listings_created);

        $this->assertNotNull(IntakeRun::query()->first()?->finished_at);
        $this->assertGreaterThan(0, Listing::query()->where('source', 'ausbildung.de')->count());
        $this->assertSame(0, Listing::query()->where('source', 'arbeitsagentur.de')->count());
        $this->assertGreaterThan(0, Listing::query()->where('source', 'azubiyo')->count());
    }

    public function test_search_keeps_older_job_pages_when_lookback_allows(): void
    {
        Carbon::setTestNow('2026-12-09 12:00:00');
        config([
            'joinera.sites.intake_search_terms' => ['mfa'],
            'joinera.sites.intake_lookback_days' => 60,
            'joinera.sites.adapters.arbeitsagentur_de.max_pages' => 5,
        ]);

        $fake = (new FakeArbeitsagenturDeHttpClient)->withPathOverrides([
            'page=1&size=25' => 'jobs_search_lookback_recent.json',
            'page=2&size=25' => 'jobs_search_lookback_mid.json',
            'page=3&size=25' => 'jobs_search_lookback_old.json',
            'page=4&size=25' => 'jobs_search_empty.json',
            'page=0&size=20' => 'ausbildung_search_empty.json',
        ]);
        $adapter = new ArbeitsagenturDeIntakeAdapter($fake);

        $search = $adapter->search();
        $jobPages = array_values(array_filter(
            $search['pages'],
            static fn (array $page): bool => ($page['channel'] ?? null) === 'jobs',
        ));
        $items = $adapter->parseList($search);
        $jobIds = array_column(
            array_filter($items, static fn (array $item): bool => ($item['kind'] ?? null) === 'job'),
            'external_id',
        );

        // Dec 1 + Oct 20 within 60d; Aug 1 is past lookback → stop without keeping page 3.
        $this->assertCount(2, $jobPages);
        $this->assertSame(['LOOKBACK-RECENT-001-S', 'LOOKBACK-MID-002-S'], array_values($jobIds));
        $this->assertNotContains('LOOKBACK-OLD-003-S', $jobIds);

        Carbon::setTestNow();
    }

    public function test_search_stops_job_pages_when_lookback_is_tight(): void
    {
        Carbon::setTestNow('2026-12-09 12:00:00');
        config([
            'joinera.sites.intake_search_terms' => ['mfa'],
            'joinera.sites.intake_lookback_days' => 30,
            'joinera.sites.adapters.arbeitsagentur_de.max_pages' => 5,
        ]);

        $fake = (new FakeArbeitsagenturDeHttpClient)->withPathOverrides([
            'page=1&size=25' => 'jobs_search_lookback_recent.json',
            'page=2&size=25' => 'jobs_search_lookback_mid.json',
            'page=3&size=25' => 'jobs_search_lookback_old.json',
            'page=0&size=20' => 'ausbildung_search_empty.json',
        ]);
        $adapter = new ArbeitsagenturDeIntakeAdapter($fake);

        $search = $adapter->search();
        $jobPages = array_values(array_filter(
            $search['pages'],
            static fn (array $page): bool => ($page['channel'] ?? null) === 'jobs',
        ));
        $items = $adapter->parseList($search);
        $jobIds = array_column(
            array_filter($items, static fn (array $item): bool => ($item['kind'] ?? null) === 'job'),
            'external_id',
        );

        // Only Dec 1 is within 30d; Oct 20 page is past lookback and not kept.
        $this->assertCount(1, $jobPages);
        $this->assertSame(['LOOKBACK-RECENT-001-S'], array_values($jobIds));

        Carbon::setTestNow();
    }
}
