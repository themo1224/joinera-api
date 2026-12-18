<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Jobs\NotifyStaffOpsChannel;
use App\Jobs\RecordApplyChallengeAlert;
use App\Jobs\RecordIntakeSiteRepeatedFailureAlert;
use App\Models\AdminAlert;
use App\Models\Application;
use App\Models\ApplyStaffSession;
use App\Models\User;
use App\Services\Apply\ReleaseApplyStaffSessionFromWorker;
use App\Services\RecordMailboxDisconnectedAlert;
use App\Models\MailboxIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class StaffAdminAlertTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_list_admin_alerts(): void
    {
        $staff = User::factory()->create(['role' => Role::Staff]);
        AdminAlert::factory()->applyChallenge(10, 1)->create();
        AdminAlert::factory()->forIntakeRun(5, 'xing')->create();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/ops/alerts')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('total', 2)
            ->assertJsonPath('unreadCount', 2)
            ->assertJsonPath('alerts.0.kind', AdminAlert::KIND_INTAKE_SITE_REPEATED_FAILURE)
            ->assertJsonPath('alerts.1.kind', AdminAlert::KIND_APPLY_CHALLENGE)
            ->assertJsonPath('alerts.1.href', '/dashboard/queue/10?takeover=true')
            ->assertJsonPath('alerts.1.status', 'unread');
    }

    public function test_candidate_cannot_list_admin_alerts(): void
    {
        $user = User::factory()->create(['role' => Role::User]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/ops/alerts')
            ->assertForbidden();
    }

    public function test_mark_read_and_mark_all_read(): void
    {
        $staff = User::factory()->create(['role' => Role::Staff]);
        $a = AdminAlert::factory()->applyChallenge(1)->create();
        $b = AdminAlert::factory()->forIntakeRun(2, 'xing')->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/ops/alerts/'.$a->id.'/read')
            ->assertOk()
            ->assertJsonPath('alert.status', 'read')
            ->assertJsonPath('unreadCount', 1);

        $this->assertNotNull($a->fresh()?->read_at);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/ops/alerts/read-all')
            ->assertOk()
            ->assertJsonPath('unreadCount', 0);

        $this->assertNotNull($b->fresh()?->read_at);
    }

    public function test_park_capacity_release_writes_admin_alert_once(): void
    {
        config(['joinera.mode_b.worker_secret' => 'worker-secret']);

        $applicant = User::factory()->create(['role' => Role::User, 'name' => 'Park Candidate']);
        $application = Application::factory()->create([
            'user_id' => $applicant->id,
            'site' => 'company',
        ]);
        $session = ApplyStaffSession::query()->create([
            'worker_session_id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
            'application_id' => $application->id,
            'block_event_id' => null,
            'apply_attempt_id' => null,
            'kind' => 'captcha',
            'status' => ApplyStaffSession::STATUS_WAITING_STAFF,
            'live_view_url' => 'http://127.0.0.1:3911/live/aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
            'page_url' => null,
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/staff-sessions/release', [
                'worker_session_id' => (string) $session->worker_session_id,
                'reason' => 'capacity',
            ])
            ->assertOk();

        $this->assertSame(1, AdminAlert::query()->where('kind', AdminAlert::KIND_STAFF_PARK_RELEASED)->count());

        // Duplicate release must not create another alert.
        $this->withHeader('X-Mode-B-Worker-Secret', 'worker-secret')
            ->postJson('/api/v1/internal/mode-b/staff-sessions/release', [
                'worker_session_id' => (string) $session->worker_session_id,
                'reason' => 'capacity',
            ])
            ->assertOk();

        $this->assertSame(1, AdminAlert::query()->where('kind', AdminAlert::KIND_STAFF_PARK_RELEASED)->count());
        $alert = AdminAlert::query()->where('kind', AdminAlert::KIND_STAFF_PARK_RELEASED)->first();
        $this->assertSame('capacity', $alert?->payload['release_reason'] ?? null);
        $this->assertSame($session->id, $alert?->payload['staff_session_id'] ?? null);
    }

    public function test_expired_park_does_not_write_staff_park_alert(): void
    {
        $applicant = User::factory()->create(['role' => Role::User]);
        $application = Application::factory()->create(['user_id' => $applicant->id]);
        $session = ApplyStaffSession::query()->create([
            'worker_session_id' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb',
            'application_id' => $application->id,
            'block_event_id' => null,
            'apply_attempt_id' => null,
            'kind' => 'captcha',
            'status' => ApplyStaffSession::STATUS_WAITING_STAFF,
            'live_view_url' => 'http://127.0.0.1:3911/live/bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb',
            'page_url' => null,
            'expires_at' => now()->addMinutes(10),
        ]);

        app(ReleaseApplyStaffSessionFromWorker::class)->handle(
            (string) $session->worker_session_id,
            ReleaseApplyStaffSessionFromWorker::REASON_EXPIRED,
        );

        $this->assertSame(0, AdminAlert::query()->where('kind', AdminAlert::KIND_STAFF_PARK_RELEASED)->count());
    }

    public function test_p0_alert_dispatches_telegram_job_when_configured(): void
    {
        Queue::fake([NotifyStaffOpsChannel::class]);

        config([
            'joinera.notifications.telegram.bot_token' => 'test-token',
            'joinera.notifications.telegram.chat_id' => '-1001',
            'joinera.notifications.push_enabled' => true,
            'joinera.notifications.quiet_hours.start' => '',
            'joinera.notifications.quiet_hours.end' => '',
        ]);

        (new RecordApplyChallengeAlert(1, 'company', 99, 'captcha', null))->handle();

        Queue::assertPushed(NotifyStaffOpsChannel::class);
    }

    public function test_intake_alert_does_not_dispatch_telegram_job(): void
    {
        Queue::fake([NotifyStaffOpsChannel::class]);

        config([
            'joinera.notifications.telegram.bot_token' => 'test-token',
            'joinera.notifications.telegram.chat_id' => '-1001',
            'joinera.notifications.push_enabled' => true,
        ]);

        (new RecordIntakeSiteRepeatedFailureAlert('xing', 7))->handle();

        Queue::assertNotPushed(NotifyStaffOpsChannel::class);
        $this->assertDatabaseHas('admin_alerts', [
            'kind' => AdminAlert::KIND_INTAKE_SITE_REPEATED_FAILURE,
        ]);
    }

    public function test_notify_job_posts_to_telegram(): void
    {
        // Create without Telegram configured so booted() does not queue a push.
        $alert = AdminAlert::factory()->applyChallenge(42, 3)->create();

        config([
            'joinera.notifications.telegram.bot_token' => 'test-token',
            'joinera.notifications.telegram.chat_id' => '-1001',
            'joinera.notifications.admin_base_url' => 'https://admin.example',
        ]);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true], 200),
        ]);

        (new NotifyStaffOpsChannel((int) $alert->id))->handle(
            app(\App\Services\AdminAlerts\BuildAdminAlertOpsItem::class),
            app(\App\Services\AdminAlerts\SendTelegramOpsMessage::class),
        );

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), 'api.telegram.org/bottest-token/sendMessage')
                && ($request['chat_id'] ?? null) === '-1001'
                && str_contains((string) ($request['text'] ?? ''), 'Live Take over available')
                && str_contains((string) ($request['text'] ?? ''), 'https://admin.example/dashboard/queue/42');
        });
    }

    public function test_quiet_hours_skip_push_dispatch(): void
    {
        Queue::fake([NotifyStaffOpsChannel::class]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-17 03:00:00', 'UTC'));

        config([
            'joinera.notifications.telegram.bot_token' => 'test-token',
            'joinera.notifications.telegram.chat_id' => '-1001',
            'joinera.notifications.push_enabled' => true,
            'joinera.notifications.quiet_hours.start' => '22:00',
            'joinera.notifications.quiet_hours.end' => '07:00',
            'joinera.notifications.quiet_hours.timezone' => 'UTC',
        ]);

        try {
            (new RecordApplyChallengeAlert(1, 'company', 99, 'captcha', null))->handle();

            Queue::assertNotPushed(NotifyStaffOpsChannel::class);
            $this->assertSame(1, AdminAlert::query()->where('kind', AdminAlert::KIND_APPLY_CHALLENGE)->count());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_mailbox_disconnect_still_writes_alert(): void
    {
        $candidate = User::factory()->create(['role' => Role::User]);
        $mailbox = MailboxIdentity::factory()->create([
            'user_id' => $candidate->id,
            'address' => 'test@gmx.de',
        ]);

        app(RecordMailboxDisconnectedAlert::class)->handle($mailbox, 'gmx_auth_failed');

        $this->assertSame(1, AdminAlert::query()->where('kind', AdminAlert::KIND_MAILBOX_DISCONNECTED)->count());
    }
}
