<?php

namespace Tests\Feature;

use App\Contracts\ModeBBrowserPort;
use App\Contracts\ModeBStaffSessionPort;
use App\Enums\ApplicationStatus;
use App\Enums\ApplyAttemptKind;
use App\Enums\Role;
use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Models\ApplyStaffSession;
use App\Models\BlockEvent;
use App\Models\Listing;
use App\Models\User;
use App\Services\Apply\CreateApplyStaffSessionFromChallenge;
use App\Services\Apply\ModeBBrowserResult;
use App\Services\Apply\RunModeBSubmitAfterDocsReady;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class StaffLiveTakeoverSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_mark_challenge_persists_staff_session_from_worker_payload(): void
    {
        Queue::fake();

        $applicant = User::factory()->create(['role' => Role::User]);
        $listing = Listing::factory()->create([
            'apply_url' => 'https://employer.example/apply',
        ]);
        $application = Application::factory()->create([
            'user_id' => $applicant->id,
            'listing_id' => $listing->id,
            'site' => 'company',
            'status' => ApplicationStatus::Applying,
        ]);
        $attempt = ApplyAttempt::query()->create([
            'application_id' => $application->id,
            'kind' => null,
        ]);

        $expires = now()->addMinutes(15)->toISOString();
        $result = ModeBBrowserResult::challenge(
            'captcha',
            [
                'block' => [
                    'kind' => 'captcha',
                    'page_url' => 'https://employer.example/apply#wall',
                    'paused' => true,
                    'staff_session_id' => '11111111-1111-1111-1111-111111111111',
                    'live_view_url' => 'http://127.0.0.1:3911/live/11111111-1111-1111-1111-111111111111',
                    'expires_at' => $expires,
                ],
            ],
            '11111111-1111-1111-1111-111111111111',
            'http://127.0.0.1:3911/live/11111111-1111-1111-1111-111111111111',
            $expires,
        );

        $this->app->instance(ModeBBrowserPort::class, new class($result) implements ModeBBrowserPort
        {
            public function __construct(private ModeBBrowserResult $result) {}

            public function submit(int $userId, string $siteId, int $applicationId): ModeBBrowserResult
            {
                return $this->result;
            }
        });

        $this->app->make(RunModeBSubmitAfterDocsReady::class)->handle($application, $attempt);

        $session = ApplyStaffSession::query()->where('application_id', $application->id)->first();
        $this->assertNotNull($session);
        $this->assertSame(ApplyStaffSession::STATUS_WAITING_STAFF, $session->status);
        $this->assertSame('captcha', $session->kind);
        $this->assertNotNull($session->block_event_id);

        $staff = User::factory()->create(['role' => Role::Staff]);

        $show = $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applications/'.$application->id);
        $show->assertOk();
        $show->assertJsonPath('staffSession.status', 'waiting_staff');
        $show->assertJsonPath('staffSession.kind', 'captcha');

        config(['joinera.mode_b.worker_url' => 'http://mode-b-worker.test']);
        \Illuminate\Support\Facades\Http::fake([
            'http://mode-b-worker.test/live/*/meta' => \Illuminate\Support\Facades\Http::response([
                'ok' => true,
                'status' => 'waiting_staff',
            ], 200),
        ]);

        $claim = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/staff-sessions/'.$session->id.'/claim');
        $claim->assertOk();
        $claim->assertJsonPath('session.status', 'staff_connected');
    }

    public function test_create_staff_session_skips_non_residual_kinds(): void
    {
        $applicant = User::factory()->create(['role' => Role::User]);
        $application = Application::factory()->create([
            'user_id' => $applicant->id,
            'status' => ApplicationStatus::Paused,
        ]);
        $attempt = ApplyAttempt::query()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Challenge,
            'stop_reason' => 'site_blocker',
        ]);
        $block = BlockEvent::query()->create([
            'user_id' => $applicant->id,
            'site' => $application->site,
            'application_id' => $application->id,
            'observed_kind' => 'site_blocker',
            'resolved_at' => null,
        ]);

        $created = $this->app->make(CreateApplyStaffSessionFromChallenge::class)->handle(
            $application,
            $attempt,
            $block,
            ModeBBrowserResult::challenge('site_blocker'),
        );

        $this->assertNull($created);
    }

    public function test_resume_staff_session_calls_continue_port(): void
    {
        $applicant = User::factory()->create(['role' => Role::User]);
        $listing = Listing::factory()->create();
        $application = Application::factory()->create([
            'user_id' => $applicant->id,
            'listing_id' => $listing->id,
            'site' => 'company',
            'status' => ApplicationStatus::Paused,
        ]);
        $attempt = ApplyAttempt::query()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Challenge,
            'stop_reason' => 'captcha',
        ]);
        $block = BlockEvent::query()->create([
            'user_id' => $applicant->id,
            'site' => 'company',
            'application_id' => $application->id,
            'observed_kind' => 'captcha',
            'resolved_at' => null,
        ]);
        $session = ApplyStaffSession::query()->create([
            'worker_session_id' => '22222222-2222-2222-2222-222222222222',
            'application_id' => $application->id,
            'block_event_id' => $block->id,
            'apply_attempt_id' => $attempt->id,
            'kind' => 'captcha',
            'status' => ApplyStaffSession::STATUS_STAFF_CONNECTED,
            'live_view_url' => 'http://127.0.0.1:3911/live/mock',
            'page_url' => 'https://employer.example/apply',
            'expires_at' => now()->addMinutes(10),
            'claimed_at' => now(),
        ]);

        $this->app->instance(ModeBStaffSessionPort::class, new class implements ModeBStaffSessionPort
        {
            public function continueStaffSession(
                string $workerSessionId,
                int $userId,
                string $siteId,
                int $applicationId,
            ): ModeBBrowserResult {
                return ModeBBrowserResult::success('staff-resume-'.$applicationId);
            }

            public function abandonStaffSession(string $workerSessionId): bool
            {
                return true;
            }

            public function extendStaffSession(string $workerSessionId): ?string
            {
                return now()->addMinutes(15)->toIso8601String();
            }
        });

        // Resume path also needs ModeBBrowserPort bound for RunModeBSubmitAfterDocsReady ctor.
        $this->app->instance(ModeBBrowserPort::class, new class implements ModeBBrowserPort
        {
            public function submit(int $userId, string $siteId, int $applicationId): ModeBBrowserResult
            {
                return ModeBBrowserResult::retryable('unused');
            }
        });

        $staff = User::factory()->create(['role' => Role::Staff]);

        $resume = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/staff-sessions/'.$session->id.'/resume');
        $resume->assertOk();
        $resume->assertJsonPath('application.status', ApplicationStatus::Submitted->value);

        $this->assertDatabaseHas('apply_staff_sessions', [
            'id' => $session->id,
            'status' => ApplyStaffSession::STATUS_COMPLETED,
        ]);
        $this->assertDatabaseMissing('block_events', [
            'id' => $block->id,
            'resolved_at' => null,
        ]);
    }

    public function test_extend_staff_session_bumps_expires_at(): void
    {
        $applicant = User::factory()->create(['role' => Role::User]);
        $application = Application::factory()->create([
            'user_id' => $applicant->id,
            'site' => 'company',
            'status' => ApplicationStatus::Paused,
        ]);
        $session = ApplyStaffSession::query()->create([
            'worker_session_id' => '33333333-3333-3333-3333-333333333333',
            'application_id' => $application->id,
            'block_event_id' => null,
            'apply_attempt_id' => null,
            'kind' => 'captcha',
            'status' => ApplyStaffSession::STATUS_STAFF_CONNECTED,
            'live_view_url' => 'http://127.0.0.1:3911/live/mock',
            'page_url' => 'https://employer.example/apply',
            'expires_at' => now()->addMinutes(2),
            'claimed_at' => now(),
        ]);

        $workerExpires = now()->addMinutes(15)->toIso8601String();
        $this->app->instance(ModeBStaffSessionPort::class, new class($workerExpires) implements ModeBStaffSessionPort
        {
            public function __construct(private string $expires) {}

            public function continueStaffSession(
                string $workerSessionId,
                int $userId,
                string $siteId,
                int $applicationId,
            ): ModeBBrowserResult {
                return ModeBBrowserResult::retryable('unused');
            }

            public function abandonStaffSession(string $workerSessionId): bool
            {
                return true;
            }

            public function extendStaffSession(string $workerSessionId): ?string
            {
                return $this->expires;
            }
        });

        $staff = User::factory()->create(['role' => Role::Staff]);
        $before = $session->expires_at?->copy();

        $extend = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/staff-sessions/'.$session->id.'/extend');
        $extend->assertOk();
        $extend->assertJsonPath('success', true);

        $session->refresh();
        $this->assertTrue($session->expires_at !== null && $before !== null && $session->expires_at->greaterThan($before));
    }

    public function test_extend_staff_session_rejects_expired(): void
    {
        $applicant = User::factory()->create(['role' => Role::User]);
        $application = Application::factory()->create([
            'user_id' => $applicant->id,
            'site' => 'company',
            'status' => ApplicationStatus::Paused,
        ]);
        $session = ApplyStaffSession::query()->create([
            'worker_session_id' => '44444444-4444-4444-4444-444444444444',
            'application_id' => $application->id,
            'block_event_id' => null,
            'apply_attempt_id' => null,
            'kind' => 'login_wall',
            'status' => ApplyStaffSession::STATUS_WAITING_STAFF,
            'live_view_url' => 'http://127.0.0.1:3911/live/mock',
            'page_url' => null,
            'expires_at' => now()->subMinute(),
        ]);

        $this->app->instance(ModeBStaffSessionPort::class, new class implements ModeBStaffSessionPort
        {
            public function continueStaffSession(
                string $workerSessionId,
                int $userId,
                string $siteId,
                int $applicationId,
            ): ModeBBrowserResult {
                return ModeBBrowserResult::retryable('unused');
            }

            public function abandonStaffSession(string $workerSessionId): bool
            {
                return true;
            }

            public function extendStaffSession(string $workerSessionId): ?string
            {
                return now()->addMinutes(15)->toIso8601String();
            }
        });

        $staff = User::factory()->create(['role' => Role::Staff]);
        $extend = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/staff-sessions/'.$session->id.'/extend');
        $extend->assertStatus(410);
        $extend->assertJsonPath('code', 'expired');
    }

    public function test_worker_release_marks_session_unavailable_with_capacity_reason(): void
    {
        config(['joinera.mode_b.worker_secret' => 'worker-secret']);

        $applicant = User::factory()->create(['role' => Role::User]);
        $application = Application::factory()->create([
            'user_id' => $applicant->id,
            'site' => 'company',
            'status' => ApplicationStatus::Paused,
        ]);
        $session = ApplyStaffSession::query()->create([
            'worker_session_id' => '55555555-5555-5555-5555-555555555555',
            'application_id' => $application->id,
            'block_event_id' => null,
            'apply_attempt_id' => null,
            'kind' => 'captcha',
            'status' => ApplyStaffSession::STATUS_WAITING_STAFF,
            'live_view_url' => 'http://127.0.0.1:3911/live/55555555-5555-5555-5555-555555555555',
            'page_url' => null,
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/staff-sessions/release', [
                'worker_session_id' => (string) $session->worker_session_id,
                'reason' => 'capacity',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('session.releaseReason', 'capacity')
            ->assertJsonPath('session.status', 'unavailable');

        $session->refresh();
        $this->assertSame(ApplyStaffSession::STATUS_ABANDONED, $session->status);
        $this->assertSame(ApplyStaffSession::RELEASE_CAPACITY, $session->release_reason);

        $staff = User::factory()->create(['role' => Role::Staff]);
        $show = $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applications/'.$application->id);
        $show->assertOk();
        $show->assertJsonPath('staffSession.status', 'unavailable');
        $show->assertJsonPath('staffSession.releaseReason', 'capacity');
    }

    public function test_live_health_marks_worker_gone_when_meta_missing(): void
    {
        config(['joinera.mode_b.worker_url' => 'http://mode-b-worker.test']);

        $applicant = User::factory()->create(['role' => Role::User]);
        $application = Application::factory()->create([
            'user_id' => $applicant->id,
            'site' => 'company',
            'status' => ApplicationStatus::Paused,
        ]);
        $workerId = '66666666-6666-6666-6666-666666666666';
        $session = ApplyStaffSession::query()->create([
            'worker_session_id' => $workerId,
            'application_id' => $application->id,
            'block_event_id' => null,
            'apply_attempt_id' => null,
            'kind' => 'login_wall',
            'status' => ApplyStaffSession::STATUS_WAITING_STAFF,
            'live_view_url' => 'http://127.0.0.1:3911/live/'.$workerId,
            'page_url' => null,
            'expires_at' => now()->addMinutes(10),
        ]);

        \Illuminate\Support\Facades\Http::fake([
            'http://mode-b-worker.test/live/'.$workerId.'/meta' => \Illuminate\Support\Facades\Http::response([
                'ok' => false,
                'detail' => 'staff_session_missing',
            ], 200),
        ]);

        $staff = User::factory()->create(['role' => Role::Staff]);
        $health = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/staff-sessions/'.$session->id.'/live-health');
        $health->assertOk();
        $health->assertJsonPath('ok', true);
        $health->assertJsonPath('alive', false);
        $health->assertJsonPath('session.releaseReason', 'worker_gone');

        $session->refresh();
        $this->assertSame(ApplyStaffSession::STATUS_ABANDONED, $session->status);
        $this->assertSame(ApplyStaffSession::RELEASE_WORKER_GONE, $session->release_reason);
    }

    public function test_claim_rejects_when_worker_park_is_gone(): void
    {
        config(['joinera.mode_b.worker_url' => 'http://mode-b-worker.test']);

        $applicant = User::factory()->create(['role' => Role::User]);
        $application = Application::factory()->create([
            'user_id' => $applicant->id,
            'site' => 'company',
            'status' => ApplicationStatus::Paused,
        ]);
        $workerId = '77777777-7777-7777-7777-777777777777';
        $session = ApplyStaffSession::query()->create([
            'worker_session_id' => $workerId,
            'application_id' => $application->id,
            'block_event_id' => null,
            'apply_attempt_id' => null,
            'kind' => 'captcha',
            'status' => ApplyStaffSession::STATUS_WAITING_STAFF,
            'live_view_url' => 'http://127.0.0.1:3911/live/'.$workerId,
            'page_url' => null,
            'expires_at' => now()->addMinutes(10),
        ]);

        \Illuminate\Support\Facades\Http::fake([
            'http://mode-b-worker.test/live/'.$workerId.'/meta' => \Illuminate\Support\Facades\Http::response([
                'ok' => false,
                'detail' => 'staff_session_missing',
            ], 200),
        ]);

        $staff = User::factory()->create(['role' => Role::Staff]);
        $claim = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/staff-sessions/'.$session->id.'/claim');
        $claim->assertStatus(409);
        $claim->assertJsonPath('code', 'unavailable');

        $session->refresh();
        $this->assertSame(ApplyStaffSession::STATUS_ABANDONED, $session->status);
        $this->assertSame(ApplyStaffSession::RELEASE_WORKER_GONE, $session->release_reason);
    }
}
