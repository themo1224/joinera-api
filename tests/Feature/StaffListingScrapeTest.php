<?php

namespace Tests\Feature;

use App\Enums\IntakeRunSiteStatus;
use App\Enums\Role;
use App\Jobs\RunSiteIntakeJob;
use App\Models\BoardScrapeState;
use App\Models\IntakeRun;
use App\Models\IntakeRunSite;
use App\Models\User;
use App\Services\StartIntakeRun;
use App\Services\StartManualBoardScrape;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StaffListingScrapeTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_defaults_when_never_scraped(): void
    {
        $staff = User::factory()->create(['role' => Role::Staff]);
        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/listings/scrape-status')
            ->assertOk()
            ->assertJsonPath('lastSuccessAt', null)
            ->assertJsonPath('running', false)
            ->assertJsonPath('runId', null)
            ->assertJsonPath('lookbackDays', StartManualBoardScrape::DEFAULT_LOOKBACK_DAYS)
            ->assertJsonPath('startedAt', null);
    }

    public function test_staff_can_start_manual_scrape_with_default_lookback(): void
    {
        Queue::fake();
        $staff = User::factory()->create(['role' => Role::Staff]);
        Sanctum::actingAs($staff);

        $this->postJson('/api/v1/listings/scrape')
            ->assertStatus(202)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('lookbackDays', StartManualBoardScrape::DEFAULT_LOOKBACK_DAYS)
            ->assertJsonPath('sites', StartManualBoardScrape::Q12_SITES);

        $run = IntakeRun::query()->first();
        $this->assertNotNull($run);
        $this->assertSame('manual', $run->trigger);
        $this->assertSame(StartManualBoardScrape::DEFAULT_LOOKBACK_DAYS, $run->lookback_days);
        $this->assertSame(StartManualBoardScrape::Q12_SITES, $run->expected_sites);
        $this->assertNull($run->finished_at);

        Queue::assertPushed(RunSiteIntakeJob::class, 3);
    }

    public function test_lookback_uses_days_since_last_success(): void
    {
        Queue::fake();
        Carbon::setTestNow('2026-12-10 12:00:00');

        BoardScrapeState::current()->markSuccessful(Carbon::parse('2026-12-05 09:00:00'));

        $staff = User::factory()->create(['role' => Role::Staff]);
        Sanctum::actingAs($staff);

        // 5 days + 1 overlap = 6
        $this->postJson('/api/v1/listings/scrape')
            ->assertStatus(202)
            ->assertJsonPath('lookbackDays', 6);

        Carbon::setTestNow();
    }

    public function test_second_scrape_while_running_returns_conflict(): void
    {
        Queue::fake();
        $staff = User::factory()->create(['role' => Role::Staff]);
        Sanctum::actingAs($staff);

        $this->postJson('/api/v1/listings/scrape')->assertStatus(202);

        $this->postJson('/api/v1/listings/scrape')
            ->assertStatus(409)
            ->assertJsonPath('code', 'scrape_already_running');
    }

    public function test_status_shows_running_run(): void
    {
        Queue::fake();
        $staff = User::factory()->create(['role' => Role::Staff]);
        Sanctum::actingAs($staff);

        $start = $this->postJson('/api/v1/listings/scrape')->assertStatus(202);
        $runId = $start->json('runId');

        $this->getJson('/api/v1/listings/scrape-status')
            ->assertOk()
            ->assertJsonPath('running', true)
            ->assertJsonPath('runId', $runId);
    }

    public function test_successful_finish_updates_last_success_at(): void
    {
        Queue::fake();
        $staff = User::factory()->create(['role' => Role::Staff]);
        Sanctum::actingAs($staff);

        $this->postJson('/api/v1/listings/scrape')->assertStatus(202);
        $run = IntakeRun::query()->firstOrFail();

        foreach (StartManualBoardScrape::Q12_SITES as $site) {
            IntakeRunSite::query()->create([
                'intake_run_id' => $run->id,
                'site' => $site,
                'status' => IntakeRunSiteStatus::Ok,
                'listings_created' => 1,
            ]);
        }

        app(StartIntakeRun::class)->markFinishedIfComplete($run->fresh());

        $run->refresh();
        $this->assertNotNull($run->finished_at);
        $this->assertNotNull(BoardScrapeState::current()->last_success_at);

        $this->getJson('/api/v1/listings/scrape-status')
            ->assertOk()
            ->assertJsonPath('running', false)
            ->assertJsonPath('lastSuccessAt', $run->finished_at->toISOString());
    }

    public function test_failed_site_does_not_update_last_success_at(): void
    {
        Queue::fake();
        $staff = User::factory()->create(['role' => Role::Staff]);
        Sanctum::actingAs($staff);

        $this->postJson('/api/v1/listings/scrape')->assertStatus(202);
        $run = IntakeRun::query()->firstOrFail();

        IntakeRunSite::query()->create([
            'intake_run_id' => $run->id,
            'site' => 'azubiyo',
            'status' => IntakeRunSiteStatus::Ok,
            'listings_created' => 1,
        ]);
        IntakeRunSite::query()->create([
            'intake_run_id' => $run->id,
            'site' => 'ausbildung.de',
            'status' => IntakeRunSiteStatus::Ok,
            'listings_created' => 1,
        ]);
        IntakeRunSite::query()->create([
            'intake_run_id' => $run->id,
            'site' => 'arbeitsagentur.de',
            'status' => IntakeRunSiteStatus::Failed,
            'error' => 'boom',
            'listings_created' => 0,
        ]);

        app(StartIntakeRun::class)->markFinishedIfComplete($run->fresh());

        $run->refresh();
        $this->assertNotNull($run->finished_at);
        $this->assertNull(BoardScrapeState::current()->last_success_at);
    }

    public function test_user_role_cannot_scrape(): void
    {
        $user = User::factory()->create(['role' => Role::User]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/listings/scrape')->assertForbidden();
        $this->getJson('/api/v1/listings/scrape-status')->assertForbidden();
    }

    public function test_status_finalizes_stale_unfinished_run(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        config(['joinera.sites.v1' => StartManualBoardScrape::Q12_SITES]);
        config(['joinera.sites.intake_stale_seconds' => 7200]);

        $run = IntakeRun::factory()->create([
            'started_at' => Carbon::parse('2026-12-09 09:53:12'),
            'finished_at' => null,
            'trigger' => 'system',
            'expected_sites' => null,
        ]);
        IntakeRunSite::query()->create([
            'intake_run_id' => $run->id,
            'site' => 'azubiyo',
            'status' => IntakeRunSiteStatus::Ok,
            'listings_created' => 12,
        ]);
        IntakeRunSite::query()->create([
            'intake_run_id' => $run->id,
            'site' => 'ausbildung.de',
            'status' => IntakeRunSiteStatus::Ok,
            'listings_created' => 0,
        ]);

        $staff = User::factory()->create(['role' => Role::Staff]);
        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/listings/scrape-status')
            ->assertOk()
            ->assertJsonPath('running', false)
            ->assertJsonPath('runId', null);

        $run->refresh();
        $this->assertNotNull($run->finished_at);
        $this->assertTrue(
            IntakeRunSite::query()
                ->where('intake_run_id', $run->id)
                ->where('site', 'arbeitsagentur.de')
                ->where('status', IntakeRunSiteStatus::Failed)
                ->exists(),
        );

        Carbon::setTestNow();
    }

    public function test_status_backfills_last_success_from_finished_ok_run(): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        config(['joinera.sites.v1' => StartManualBoardScrape::Q12_SITES]);

        $finishedAt = Carbon::parse('2026-12-09 09:53:11');
        $run = IntakeRun::factory()->create([
            'started_at' => Carbon::parse('2026-12-09 09:19:03'),
            'finished_at' => $finishedAt,
            'trigger' => 'system',
            'expected_sites' => StartManualBoardScrape::Q12_SITES,
        ]);
        foreach (StartManualBoardScrape::Q12_SITES as $site) {
            IntakeRunSite::query()->create([
                'intake_run_id' => $run->id,
                'site' => $site,
                'status' => IntakeRunSiteStatus::Ok,
                'listings_created' => 1,
            ]);
        }

        $this->assertNull(BoardScrapeState::current()->last_success_at);

        $staff = User::factory()->create(['role' => Role::Staff]);
        Sanctum::actingAs($staff);

        $this->getJson('/api/v1/listings/scrape-status')
            ->assertOk()
            ->assertJsonPath('running', false)
            ->assertJsonPath('lastSuccessAt', $finishedAt->toISOString());

        Carbon::setTestNow();
    }
}
