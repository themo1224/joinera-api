<?php

namespace Tests\Feature;

use App\Enums\MailboxMessageDirection;
use App\Enums\MailboxState;
use App\Enums\Role;
use App\Jobs\SyncGmxMailboxJob;
use App\Models\AdminAlert;
use App\Models\MailboxIdentity;
use App\Models\MailboxMessage;
use App\Models\SiteIdentity;
use App\Models\User;
use App\Services\FakeMailboxInboundSync;
use App\Services\FakeMailboxOutboundMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MailboxTest extends TestCase
{
    use RefreshDatabase;

    private FakeMailboxInboundSync $fakeInbound;

    private FakeMailboxOutboundMailer $fakeOutbound;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'joinera.mailbox.mode' => 'gmx_manual',
            'joinera.mailbox.driver' => 'fake',
            'joinera.mailbox.allowed_hosts' => ['gmx.de', 'gmx.net'],
        ]);

        $this->fakeInbound = $this->app->make(FakeMailboxInboundSync::class);
        $this->fakeOutbound = $this->app->make(FakeMailboxOutboundMailer::class);
    }

    public function test_candidate_self_post_mailbox_is_rejected(): void
    {
        $user = User::factory()->create(['name' => 'Anna Schmidt']);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/mailbox', [
                'address' => 'anna@gmx.de',
                'password' => 'Secret1!!x',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'mailbox_self_provision_disabled');

        $this->assertDatabaseCount('mailbox_identities', 0);
    }

    public function test_admin_attach_gmx_credentials_ready_and_hides_password(): void
    {
        $admin = User::factory()->admin()->create();
        $candidate = User::factory()->create(['name' => 'Anna Schmidt']);

        $response = $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/mailbox/credentials', [
                'address' => 'anna.schmidt@gmx.de',
                'password' => 'GmxSecret1!',
            ])
            ->assertOk()
            ->assertJsonPath('address', 'anna.schmidt@gmx.de')
            ->assertJsonPath('domain', 'gmx.de')
            ->assertJsonPath('state', 'ready');

        $payload = $response->json();
        $this->assertArrayNotHasKey('password', $payload);
        $this->assertArrayNotHasKey('secret', $payload);

        $mailbox = MailboxIdentity::query()->where('user_id', $candidate->id)->first();
        $this->assertNotNull($mailbox);
        $this->assertSame('GmxSecret1!', $mailbox->password);
        $this->assertSame(MailboxState::Ready, $mailbox->state);

        $sites = config('joinera.sites.v1', []);
        $this->assertNotEmpty($sites);
        foreach ($sites as $site) {
            $this->assertDatabaseHas('site_identities', [
                'user_id' => $candidate->id,
                'site' => $site,
                'site_login' => 'anna.schmidt@gmx.de',
            ]);
            $identity = SiteIdentity::query()
                ->where('user_id', $candidate->id)
                ->where('site', $site)
                ->first();
            $this->assertNotNull($identity);
            $this->assertSame('GmxSecret1!', $identity->secret);
        }
    }

    public function test_attach_rejects_weak_password(): void
    {
        $admin = User::factory()->admin()->create();
        $candidate = User::factory()->create();

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/mailbox/credentials', [
                'address' => 'anna@gmx.de',
                'password' => 'weak',
            ])
            ->assertStatus(422);

        $this->assertDatabaseCount('mailbox_identities', 0);
        $this->assertDatabaseCount('site_identities', 0);
    }

    public function test_attach_does_not_overwrite_custom_site_login(): void
    {
        config(['joinera.sites.v1' => ['azubiyo', 'ausbildung.de']]);

        $admin = User::factory()->admin()->create();
        $candidate = User::factory()->create();

        SiteIdentity::query()->create([
            'user_id' => $candidate->id,
            'site' => 'azubiyo',
            'site_login' => 'custom@example.com',
            'secret' => 'CustomPass1!',
            'state' => 'healthy',
            'paused' => false,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/mailbox/credentials', [
                'address' => 'anna@gmx.de',
                'password' => 'GmxSecret1!',
            ])
            ->assertOk();

        $azubiyo = SiteIdentity::query()
            ->where('user_id', $candidate->id)
            ->where('site', 'azubiyo')
            ->first();
        $this->assertNotNull($azubiyo);
        $this->assertSame('custom@example.com', $azubiyo->site_login);
        $this->assertSame('CustomPass1!', $azubiyo->secret);

        $ausbildung = SiteIdentity::query()
            ->where('user_id', $candidate->id)
            ->where('site', 'ausbildung.de')
            ->first();
        $this->assertNotNull($ausbildung);
        $this->assertSame('anna@gmx.de', $ausbildung->site_login);
        $this->assertSame('GmxSecret1!', $ausbildung->secret);
    }

    public function test_attach_auth_failure_sets_failed_and_returns_422(): void
    {
        $this->fakeInbound->failAuth();

        $admin = User::factory()->admin()->create();
        $candidate = User::factory()->create(['name' => 'Anna Schmidt']);

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/mailbox/credentials', [
                'address' => 'anna.schmidt@gmx.de',
                'password' => 'BadPass1!!x',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'gmx_auth_failed')
            ->assertJsonPath('state', 'failed')
            ->assertJsonPath('lastSyncError', 'gmx_auth_failed');

        $this->assertDatabaseHas('mailbox_identities', [
            'user_id' => $candidate->id,
            'address' => 'anna.schmidt@gmx.de',
            'state' => MailboxState::Failed->value,
            'last_sync_error' => 'gmx_auth_failed',
        ]);

        $this->assertSame(
            1,
            AdminAlert::query()->where('kind', AdminAlert::KIND_MAILBOX_DISCONNECTED)->count(),
        );

        // Retry with same auth failure must not create a duplicate alert.
        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/mailbox/credentials', [
                'address' => 'anna.schmidt@gmx.de',
                'password' => 'StillBad1!x',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'gmx_auth_failed');

        $this->assertSame(
            1,
            AdminAlert::query()->where('kind', AdminAlert::KIND_MAILBOX_DISCONNECTED)->count(),
        );
    }

    public function test_attach_rejects_non_gmx_host(): void
    {
        $admin = User::factory()->admin()->create();
        $candidate = User::factory()->create();

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/mailbox/credentials', [
                'address' => 'anna@gmail.com',
                'password' => 'Secret1!!x',
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_gmx_address');

        $this->assertDatabaseCount('mailbox_identities', 0);
    }

    public function test_attach_rejects_taken_address(): void
    {
        $admin = User::factory()->admin()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();

        MailboxIdentity::factory()->for($first)->ready()->create([
            'address' => 'shared@gmx.de',
            'domain' => 'gmx.de',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/users/'.$second->id.'/mailbox/credentials', [
                'address' => 'shared@gmx.de',
                'password' => 'Secret1!!x',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'mailbox_taken');
    }

    public function test_reattach_overwrites_password_and_re_verifies(): void
    {
        $admin = User::factory()->admin()->create();
        $candidate = User::factory()->create();

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/mailbox/credentials', [
                'address' => 'anna@gmx.net',
                'password' => 'FirstPass1!',
            ])
            ->assertOk()
            ->assertJsonPath('domain', 'gmx.net');

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/mailbox/credentials', [
                'address' => 'anna@gmx.net',
                'password' => 'SecondPass1!',
            ])
            ->assertOk()
            ->assertJsonPath('state', 'ready');

        $mailbox = $candidate->fresh()->mailboxIdentity;
        $this->assertNotNull($mailbox);
        $this->assertSame('SecondPass1!', $mailbox->password);
        $this->assertSame(1, MailboxIdentity::query()->where('user_id', $candidate->id)->count());
    }

    public function test_staff_can_attach_is_forbidden_admin_only(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/mailbox/credentials', [
                'address' => 'anna@gmx.de',
                'password' => 'Secret1!!x',
            ])
            ->assertForbidden();
    }

    public function test_staff_mailbox_show_has_sync_fields_without_password(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        MailboxIdentity::factory()->for($candidate)->ready()->create([
            'address' => 'cara@gmx.de',
            'domain' => 'gmx.de',
            'last_synced_at' => now(),
            'last_sync_error' => null,
        ]);

        $response = $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/users/'.$candidate->id.'/mailbox')
            ->assertOk()
            ->assertJsonPath('address', 'cara@gmx.de')
            ->assertJsonPath('domain', 'gmx.de')
            ->assertJsonPath('state', 'ready');

        $payload = $response->json();
        $this->assertArrayNotHasKey('password', $payload);
        $this->assertArrayHasKey('lastSyncedAt', $payload);
        $this->assertArrayHasKey('lastSyncError', $payload);
    }

    public function test_staff_lists_and_replies_to_messages(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $mailbox = MailboxIdentity::factory()->for($candidate)->ready()->create([
            'address' => 'anna@gmx.de',
            'domain' => 'gmx.de',
        ]);

        $inbound = MailboxMessage::query()->create([
            'mailbox_identity_id' => $mailbox->id,
            'provider_message_id' => '<inbound-1@employer.test>',
            'direction' => MailboxMessageDirection::Inbound,
            'from_address' => 'hr@employer.test',
            'to_address' => 'anna@gmx.de',
            'subject' => 'Interview',
            'body_text' => 'Can you interview next week?',
            'received_at' => now(),
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/users/'.$candidate->id.'/mailbox/messages')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('messages.0.id', $inbound->id)
            ->assertJsonPath('messages.0.subject', 'Interview');

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/users/'.$candidate->id.'/mailbox/messages/'.$inbound->id.'/reply', [
                'body' => 'Yes, Tuesday works.',
            ])
            ->assertCreated()
            ->assertJsonPath('direction', 'outbound')
            ->assertJsonPath('bodyText', 'Yes, Tuesday works.')
            ->assertJsonPath('inReplyToMessageId', $inbound->id);

        $this->assertCount(1, $this->fakeOutbound->sent());
        $this->assertDatabaseHas('mailbox_messages', [
            'mailbox_identity_id' => $mailbox->id,
            'direction' => MailboxMessageDirection::Outbound->value,
            'body_text' => 'Yes, Tuesday works.',
            'in_reply_to_message_id' => $inbound->id,
        ]);
    }

    public function test_candidate_cannot_list_or_reply_staff_message_routes(): void
    {
        $candidate = User::factory()->create();
        $mailbox = MailboxIdentity::factory()->for($candidate)->ready()->create([
            'address' => 'anna@gmx.de',
            'domain' => 'gmx.de',
        ]);
        $inbound = MailboxMessage::query()->create([
            'mailbox_identity_id' => $mailbox->id,
            'provider_message_id' => '<inbound-2@employer.test>',
            'direction' => MailboxMessageDirection::Inbound,
            'from_address' => 'hr@employer.test',
            'to_address' => 'anna@gmx.de',
            'subject' => 'Hello',
            'body_text' => 'Hi',
            'received_at' => now(),
        ]);

        $this->actingAs($candidate, 'sanctum')
            ->getJson('/api/v1/users/'.$candidate->id.'/mailbox/messages')
            ->assertForbidden();

        $this->actingAs($candidate, 'sanctum')
            ->postJson('/api/v1/users/'.$candidate->id.'/mailbox/messages/'.$inbound->id.'/reply', [
                'body' => 'nope',
            ])
            ->assertForbidden();
    }

    public function test_sync_job_upserts_inbound_idempotently_and_auth_fail_marks_failed(): void
    {
        $candidate = User::factory()->create();
        $mailbox = MailboxIdentity::factory()->for($candidate)->ready()->create([
            'address' => 'anna@gmx.de',
            'domain' => 'gmx.de',
            'password' => 'ok',
        ]);

        $payload = [
            'provider_message_id' => '<dup@employer.test>',
            'from_address' => 'hr@employer.test',
            'to_address' => 'anna@gmx.de',
            'subject' => 'Offer',
            'body_text' => 'Congrats',
        ];

        $recordAlert = $this->app->make(\App\Services\RecordMailboxDisconnectedAlert::class);

        $this->fakeInbound->queueInbound('anna@gmx.de', $payload);
        (new SyncGmxMailboxJob($mailbox->id))->handle($this->fakeInbound, $recordAlert);
        $this->assertSame(1, MailboxMessage::query()->where('mailbox_identity_id', $mailbox->id)->count());

        $this->fakeInbound->queueInbound('anna@gmx.de', $payload);
        (new SyncGmxMailboxJob($mailbox->id))->handle($this->fakeInbound, $recordAlert);
        $this->assertSame(1, MailboxMessage::query()->where('mailbox_identity_id', $mailbox->id)->count());

        $this->fakeInbound->failAuth();
        (new SyncGmxMailboxJob($mailbox->id))->handle($this->fakeInbound, $recordAlert);

        $mailbox->refresh();
        $this->assertSame(MailboxState::Failed, $mailbox->state);
        $this->assertSame('gmx_auth_failed', $mailbox->last_sync_error);
        $this->assertSame(
            1,
            AdminAlert::query()->where('kind', AdminAlert::KIND_MAILBOX_DISCONNECTED)->count(),
        );
    }

    public function test_two_candidates_may_share_gmx_de_domain_but_not_address(): void
    {
        $admin = User::factory()->admin()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/users/'.$first->id.'/mailbox/credentials', [
                'address' => 'one@gmx.de',
                'password' => 'Secret1!!a',
            ])
            ->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/users/'.$second->id.'/mailbox/credentials', [
                'address' => 'two@gmx.de',
                'password' => 'Secret2!!b',
            ])
            ->assertOk()
            ->assertJsonPath('domain', 'gmx.de');

        $this->assertSame(2, MailboxIdentity::query()->where('domain', 'gmx.de')->count());
        $this->assertSame(Role::User, $first->fresh()->role);
    }

    public function test_sync_all_job_dispatches_per_ready_and_failed_mailbox(): void
    {
        Queue::fake();

        $ready = MailboxIdentity::factory()->ready()->create([
            'address' => 'ready@gmx.de',
            'domain' => 'gmx.de',
        ]);
        $failed = MailboxIdentity::factory()->create([
            'address' => 'failed@gmx.de',
            'domain' => 'gmx.de',
            'state' => MailboxState::Failed,
            'password' => 'ok',
            'last_sync_error' => 'gmx_auth_failed',
        ]);
        MailboxIdentity::factory()->pending()->create([
            'address' => 'pending@gmx.de',
            'domain' => 'gmx.de',
        ]);

        (new \App\Jobs\SyncAllReadyGmxMailboxesJob)->handle();

        $pushed = [];
        Queue::assertPushed(SyncGmxMailboxJob::class, function (SyncGmxMailboxJob $job) use (&$pushed): bool {
            $pushed[] = $job->mailboxIdentityId;

            return true;
        });
        $this->assertEqualsCanonicalizing([$ready->id, $failed->id], $pushed);
    }

    public function test_staff_sync_now_upserts_and_returns_count(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        MailboxIdentity::factory()->for($candidate)->ready()->create([
            'address' => 'anna@gmx.de',
            'domain' => 'gmx.de',
            'password' => 'ok',
            'last_sync_error' => 'gmx_sync_failed',
        ]);

        $this->fakeInbound->queueInbound('anna@gmx.de', [
            'provider_message_id' => '<sync-now@employer.test>',
            'from_address' => 'hr@employer.test',
            'to_address' => 'anna@gmx.de',
            'subject' => 'Synced',
            'body_text' => 'Hello from sync now',
        ]);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/users/'.$candidate->id.'/mailbox/sync')
            ->assertOk()
            ->assertJsonPath('state', 'ready')
            ->assertJsonPath('upserted', 1)
            ->assertJsonPath('lastSyncError', null);

        $this->assertDatabaseHas('mailbox_messages', [
            'provider_message_id' => '<sync-now@employer.test>',
            'subject' => 'Synced',
        ]);
    }

    public function test_attach_dispatches_sync_job_when_ready(): void
    {
        Queue::fake();

        $admin = User::factory()->admin()->create();
        $candidate = User::factory()->create();

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/mailbox/credentials', [
                'address' => 'anna@gmx.de',
                'password' => 'Secret1!!x',
            ])
            ->assertOk();

        $mailbox = MailboxIdentity::query()->where('user_id', $candidate->id)->first();
        $this->assertNotNull($mailbox);

        Queue::assertPushed(SyncGmxMailboxJob::class, function (SyncGmxMailboxJob $job) use ($mailbox): bool {
            return $job->mailboxIdentityId === $mailbox->id;
        });
    }
}
