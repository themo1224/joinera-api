<?php

namespace Tests\Feature;

use App\Contracts\SiteIntakeAdapter;
use App\Enums\ListingKind;
use App\Events\ListingCreated;
use App\Jobs\RecordIntakeSiteRepeatedFailureAlert;
use App\Jobs\RunSiteIntakeJob;
use App\Models\AdminAlert;
use App\Models\IntakeRun;
use App\Models\Listing;
use App\Models\User;
use App\Services\FixtureSiteIntakeAdapter;
use App\Services\SiteIntakeAdapterRegistry;
use App\Services\ThrowingSiteIntakeAdapter;
use App\Services\UpsertListing;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class IntakeTest extends TestCase
{
    use RefreshDatabase;

    public function test_fixture_crawl_inserts_job_and_ausbildung_and_emits_listing_created_twice(): void
    {
        Event::fake([ListingCreated::class]);

        $this->registerFixtureSite('fixture_a');
        config(['joinera.sites.v1' => ['fixture_a']]);

        $this->artisan('intake:run')->assertSuccessful();

        $this->assertSame(1, Listing::query()->where('kind', ListingKind::Job)->count());
        $this->assertSame(1, Listing::query()->where('kind', ListingKind::Ausbildung)->count());
        Event::assertDispatchedTimes(ListingCreated::class, 2);

        $job = Listing::query()->where('external_id', 'job-1')->first();
        $this->assertNotNull($job);
        $this->assertSame('https://example.test/jobs/1/apply', $job->apply_url);
        $this->assertSame('Ausbildung MFA in Berlin.', $job->description);
        $this->assertSame('B1 German', $job->language_requirement);
        $this->assertSame('Bachelor', $job->education_requirement);
        $this->assertSame('DE', $job->country);
        $this->assertNotNull($job->posted_at);
        $this->assertTrue($job->posted_at->equalTo('2026-11-01T10:00:00+00:00'));

        $ausbildung = Listing::query()->where('external_id', 'ausbildung-1')->first();
        $this->assertNotNull($ausbildung);
        $this->assertSame(
            'https://karriere.tech-ag.example.test/ausbildung/1/bewerben',
            $ausbildung->apply_url,
        );
        $this->assertNull($ausbildung->description);
        $this->assertNull($ausbildung->language_requirement);
        $this->assertNull($ausbildung->education_requirement);
        $this->assertSame('DE', $ausbildung->country);
        $this->assertNull($ausbildung->posted_at);
    }

    public function test_upsert_listing_persists_prd_fields_on_create(): void
    {
        $result = $this->app->make(UpsertListing::class)->handle('fixture_a', [
            'external_id' => 'prd-1',
            'kind' => 'job',
            'title' => 'Nurse',
            'company' => 'Klinik',
            'city' => 'Hamburg',
            'url' => 'https://example.test/prd-1',
            'apply_url' => 'https://example.test/prd-1/apply',
            'description' => 'Ward nurse role.',
            'language_requirement' => 'B2 German',
            'education_requirement' => 'Abitur',
            'country' => 'de',
            'posted_at' => '2026-10-15 08:30:00',
        ]);

        $this->assertNotNull($result);
        $this->assertTrue($result['created']);

        $listing = $result['listing']->fresh();
        $this->assertSame('https://example.test/prd-1/apply', $listing->apply_url);
        $this->assertSame('Ward nurse role.', $listing->description);
        $this->assertSame('B2 German', $listing->language_requirement);
        $this->assertSame('Abitur', $listing->education_requirement);
        $this->assertSame('DE', $listing->country);
        $this->assertNotNull($listing->posted_at);
        $this->assertTrue($listing->posted_at->equalTo('2026-10-15 08:30:00'));
    }

    public function test_upsert_listing_drops_when_company_apply_url_missing(): void
    {
        $this->expectException(\App\Exceptions\ListingDroppedException::class);
        $this->expectExceptionMessage('no usable company apply URL');

        $this->app->make(UpsertListing::class)->handle('azubiyo', [
            'external_id' => 'drop-board-only-1',
            'kind' => 'ausbildung',
            'title' => 'Kaufmann Büromanagement',
            'company' => 'Firma GmbH',
            'city' => 'Hamburg',
            'url' => 'https://www.azubiyo.de/stellenanzeigen/drop-board-only-1/',
            'apply_url' => 'https://www.azubiyo.de/stellenanzeigen/drop-board-only-1/bewerben/',
            'country' => 'DE',
        ]);
    }

    public function test_upsert_listing_upgrades_null_apply_url_to_company_on_resee(): void
    {
        $listing = Listing::query()->create([
            'source' => 'azubiyo',
            'external_id' => 'upgrade-1',
            'fingerprint' => hash('sha256', 'upgrade-1'),
            'kind' => ListingKind::Ausbildung,
            'title' => 'Kaufmann Büromanagement',
            'company' => 'Firma GmbH',
            'city' => 'Hamburg',
            'url' => 'https://www.azubiyo.de/stellenanzeigen/upgrade-1/',
            'apply_url' => null,
            'country' => 'DE',
            'first_seen_at' => now()->subDay(),
            'last_seen_at' => now()->subDay(),
        ]);

        $second = $this->app->make(UpsertListing::class)->handle('azubiyo', [
            'external_id' => 'upgrade-1',
            'kind' => 'ausbildung',
            'title' => 'Kaufmann Büromanagement',
            'company' => 'Firma GmbH',
            'city' => 'Hamburg',
            'url' => 'https://www.azubiyo.de/stellenanzeigen/upgrade-1/',
            'apply_url' => 'https://karriere.firma.example.test/jobs/upgrade-1/bewerben',
            'country' => 'DE',
        ]);

        $this->assertNotNull($second);
        $this->assertFalse($second['created']);
        $this->assertTrue($listing->is($second['listing']));
        $fresh = $second['listing']->fresh();
        $this->assertSame(
            'https://karriere.firma.example.test/jobs/upgrade-1/bewerben',
            $fresh->apply_url,
        );
        $this->assertSame('https://www.azubiyo.de/stellenanzeigen/upgrade-1/', $fresh->url);
    }

    public function test_upsert_listing_normalizes_bare_company_apply_url_to_https(): void
    {
        $result = $this->app->make(UpsertListing::class)->handle('arbeitsagentur.de', [
            'external_id' => 'normalize-1',
            'kind' => 'job',
            'title' => 'Fachinformatiker',
            'company' => 'Firma GmbH',
            'city' => 'Berlin',
            'url' => 'https://www.arbeitsagentur.de/jobsuche/stelle/normalize-1',
            'apply_url' => 'www.temperso.de/jobs/apply',
            'country' => 'DE',
        ]);

        $this->assertNotNull($result);
        $this->assertTrue($result['created']);
        $this->assertSame('https://www.temperso.de/jobs/apply', $result['listing']->fresh()?->apply_url);
    }

    public function test_same_external_id_on_second_run_updates_last_seen_at_only(): void
    {
        Event::fake([ListingCreated::class]);

        $this->registerFixtureSite('fixture_a');
        config(['joinera.sites.v1' => ['fixture_a']]);

        $this->artisan('intake:run')->assertSuccessful();

        $listing = Listing::query()->where('external_id', 'job-1')->first();
        $this->assertNotNull($listing);
        $firstSeen = $listing->first_seen_at->copy();
        $lastSeen = $listing->last_seen_at->copy();

        $this->travel(5)->minutes();

        Event::fake([ListingCreated::class]);
        $this->artisan('intake:run')->assertSuccessful();

        $listing->refresh();
        $this->assertTrue($listing->first_seen_at->equalTo($firstSeen));
        $this->assertTrue($listing->last_seen_at->greaterThan($lastSeen));
        $this->assertSame(1, Listing::query()->where('external_id', 'job-1')->count());
        Event::assertNotDispatched(ListingCreated::class);
    }

    public function test_curated_row_without_kind_reports_error_and_keeps_sibling(): void
    {
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/listings/import', [
                'rows' => [
                    [
                        'source' => 'curated',
                        'external_id' => 'c-1',
                        'kind' => 'job',
                        'title' => 'Nurse',
                        'company' => 'Klinik',
                        'city' => 'Hamburg',
                        'url' => 'https://example.test/c-1',
                        'apply_url' => 'https://karriere.klinik.example.test/jobs/c-1/apply',
                        'country' => 'DE',
                    ],
                    [
                        'source' => 'curated',
                        'external_id' => 'c-2',
                        'title' => 'Missing Kind',
                        'company' => 'Klinik',
                        'city' => 'Hamburg',
                        'url' => 'https://example.test/c-2',
                        'apply_url' => 'https://karriere.klinik.example.test/jobs/c-2/apply',
                        'country' => 'DE',
                    ],
                ],
            ])
            ->assertOk();

        $this->assertSame(1, $response->json('imported'));
        $this->assertSame('kind_required', $response->json('errors.0.code'));
        $this->assertSame(1, Listing::query()->count());
        $this->assertDatabaseHas('listings', ['external_id' => 'c-1']);
        $this->assertDatabaseMissing('listings', ['external_id' => 'c-2']);
    }

    public function test_non_de_fixture_row_is_absent_when_allow_non_de_false(): void
    {
        config([
            'joinera.sites.v1' => ['fixture_a'],
            'joinera.sites.allow_non_de' => false,
        ]);

        $adapter = (new FixtureSiteIntakeAdapter)->includeNonDe();
        $this->app->make(SiteIntakeAdapterRegistry::class)->register('fixture_a', $adapter);

        $this->artisan('intake:run')->assertSuccessful();

        $this->assertSame(2, Listing::query()->count());
        $this->assertDatabaseMissing('listings', ['external_id' => 'job-at-1']);
    }

    public function test_user_post_listings_import_is_403(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/listings/import', [
                'rows' => [
                    [
                        'source' => 'curated',
                        'kind' => 'job',
                        'title' => 'X',
                        'company' => 'Y',
                        'city' => 'Z',
                        'url' => 'https://example.test/x',
                    ],
                ],
            ])
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');

        $this->assertDatabaseCount('listings', 0);
    }

    public function test_site_a_throwing_still_persists_listing_from_site_b(): void
    {
        config(['joinera.sites.v1' => ['site_a', 'site_b']]);

        $registry = $this->app->make(SiteIntakeAdapterRegistry::class);
        $registry->register('site_a', new ThrowingSiteIntakeAdapter);
        $registry->register('site_b', new FixtureSiteIntakeAdapter);

        $this->artisan('intake:run')->assertSuccessful();

        $this->assertGreaterThanOrEqual(1, Listing::query()->where('source', 'site_b')->count());
        $this->assertSame(0, Listing::query()->where('source', 'site_a')->count());
    }

    public function test_intake_payload_with_user_session_id_is_rejected_before_insert(): void
    {
        try {
            $this->app->make(UpsertListing::class)->handle('fixture_a', [
                'external_id' => 'bad-1',
                'kind' => 'job',
                'title' => 'Bad',
                'company' => 'Co',
                'city' => 'Berlin',
                'url' => 'https://example.test/bad',
                'country' => 'DE',
                'user_id' => 99,
                'session_id' => 'sess-1',
            ]);
            $this->fail('Expected IntakeIdentityContextException was not thrown.');
        } catch (\App\Exceptions\IntakeIdentityContextException) {
            // expected
        }

        $this->assertDatabaseCount('listings', 0);
    }

    public function test_empty_sites_v1_completes_with_run_row_and_zero_listings(): void
    {
        config(['joinera.sites.v1' => []]);

        $this->artisan('intake:run')->assertSuccessful();

        $run = IntakeRun::query()->first();
        $this->assertNotNull($run);
        $this->assertNotNull($run->finished_at);
        $this->assertSame(0, $run->sites()->count());
        $this->assertDatabaseCount('listings', 0);
    }

    public function test_intake_jobs_are_dispatched_on_intake_queue(): void
    {
        Queue::fake();

        $this->registerFixtureSite('fixture_a');
        config(['joinera.sites.v1' => ['fixture_a']]);

        $this->artisan('intake:run')->assertSuccessful();

        Queue::assertPushedOn('intake', RunSiteIntakeJob::class);
    }

    public function test_repeated_site_failure_writes_admin_alert_on_alerts_queue(): void
    {
        Queue::fake([RecordIntakeSiteRepeatedFailureAlert::class]);

        config(['joinera.sites.v1' => ['site_a']]);
        $this->app->make(SiteIntakeAdapterRegistry::class)
            ->register('site_a', new ThrowingSiteIntakeAdapter);

        $this->artisan('intake:run')->assertSuccessful();

        $firstRun = IntakeRun::query()->first();
        $this->assertNotNull($firstRun);
        $this->assertNotNull($firstRun->fresh()->finished_at);

        Queue::fake([RecordIntakeSiteRepeatedFailureAlert::class]);
        $this->artisan('intake:run')->assertSuccessful();

        Queue::assertPushedOn('alerts', RecordIntakeSiteRepeatedFailureAlert::class);

        (new RecordIntakeSiteRepeatedFailureAlert('site_a', (int) IntakeRun::query()->max('id')))->handle();

        $this->assertDatabaseHas('admin_alerts', [
            'kind' => AdminAlert::KIND_INTAKE_SITE_REPEATED_FAILURE,
            'site' => 'site_a',
        ]);
    }

    public function test_import_rejects_identity_context_without_rolling_back_siblings(): void
    {
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/listings/import', [
                'rows' => [
                    [
                        'source' => 'curated',
                        'external_id' => 'ok-1',
                        'kind' => 'job',
                        'title' => 'Ok',
                        'company' => 'Co',
                        'city' => 'Berlin',
                        'url' => 'https://example.test/ok',
                        'apply_url' => 'https://karriere.co.example.test/jobs/ok-1/apply',
                        'country' => 'DE',
                    ],
                    [
                        'source' => 'curated',
                        'external_id' => 'bad-1',
                        'kind' => 'job',
                        'title' => 'Bad',
                        'company' => 'Co',
                        'city' => 'Berlin',
                        'url' => 'https://example.test/bad',
                        'apply_url' => 'https://karriere.co.example.test/jobs/bad-1/apply',
                        'country' => 'DE',
                        'site_identity_id' => 1,
                    ],
                ],
            ])
            ->assertOk();

        $this->assertSame(1, $response->json('imported'));
        $this->assertSame('intake_identity_context', $response->json('errors.0.code'));
        $this->assertSame(1, Listing::query()->count());
    }

    public function test_intake_drops_listings_outside_lookback_window(): void
    {
        Event::fake([ListingCreated::class]);
        Carbon::setTestNow('2026-12-09 12:00:00');

        config([
            'joinera.sites.v1' => ['lookback_fixture'],
            'joinera.sites.intake_lookback_days' => 30,
        ]);

        $adapter = new class implements SiteIntakeAdapter
        {
            public function search(): array
            {
                return ['body' => 'lookback'];
            }

            public function parseList(array $searchResult): array
            {
                return [
                    ['external_id' => 'old-1', 'url' => 'https://example.test/old-1'],
                    ['external_id' => 'new-1', 'url' => 'https://example.test/new-1'],
                ];
            }

            public function parseDetail(array $listItem): array
            {
                $id = (string) ($listItem['external_id'] ?? '');

                return [
                    'external_id' => $id,
                    'kind' => 'ausbildung',
                    'category' => 'mfa',
                    'title' => 'Ausbildung MFA',
                    'company' => 'Lookback GmbH',
                    'city' => 'Berlin',
                    'url' => (string) ($listItem['url'] ?? ''),
                    'apply_url' => 'https://karriere.lookback.example.test/apply/'.$id,
                    'country' => 'DE',
                    'posted_at' => $id === 'old-1' ? '2026-10-01' : '2026-12-01',
                ];
            }
        };

        $this->app->make(SiteIntakeAdapterRegistry::class)
            ->register('lookback_fixture', $adapter);

        $this->artisan('intake:run')->assertSuccessful();

        $this->assertSame(0, Listing::query()->where('external_id', 'old-1')->count());
        $this->assertSame(1, Listing::query()->where('external_id', 'new-1')->count());

        Carbon::setTestNow();
    }

    public function test_intake_continues_after_per_listing_detail_failure(): void
    {
        Event::fake([ListingCreated::class]);

        config(['joinera.sites.v1' => ['detail_fail_fixture']]);

        $adapter = new class implements SiteIntakeAdapter
        {
            public function search(): array
            {
                return ['body' => 'detail-fail'];
            }

            public function parseList(array $searchResult): array
            {
                return [
                    ['external_id' => 'boom-1', 'url' => 'https://example.test/boom-1'],
                    ['external_id' => 'ok-1', 'url' => 'https://example.test/ok-1'],
                ];
            }

            public function parseDetail(array $listItem): array
            {
                $id = (string) ($listItem['external_id'] ?? '');

                if ($id === 'boom-1') {
                    throw new \RuntimeException('HTTP request returned status code 404');
                }

                return [
                    'external_id' => $id,
                    'kind' => 'ausbildung',
                    'category' => 'mfa',
                    'title' => 'Ausbildung MFA',
                    'company' => 'Ok GmbH',
                    'city' => 'Berlin',
                    'url' => (string) ($listItem['url'] ?? ''),
                    'apply_url' => 'https://karriere.ok.example.test/apply/'.$id,
                    'country' => 'DE',
                    'posted_at' => '2026-12-01',
                ];
            }
        };

        $this->app->make(SiteIntakeAdapterRegistry::class)
            ->register('detail_fail_fixture', $adapter);

        $this->artisan('intake:run')->assertSuccessful();

        $site = \App\Models\IntakeRunSite::query()->where('site', 'detail_fail_fixture')->first();
        $this->assertNotNull($site);
        $this->assertSame(\App\Enums\IntakeRunSiteStatus::Ok, $site->status);
        $this->assertSame(1, $site->listings_created);
        $this->assertSame(1, Listing::query()->where('external_id', 'ok-1')->count());
        $this->assertSame(0, Listing::query()->where('external_id', 'boom-1')->count());
    }

    private function registerFixtureSite(string $site): void
    {
        $this->app->make(SiteIntakeAdapterRegistry::class)
            ->register($site, new FixtureSiteIntakeAdapter);
    }
}
