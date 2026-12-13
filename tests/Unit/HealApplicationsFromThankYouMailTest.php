<?php

namespace Tests\Unit;

use App\Enums\ApplicationStatus;
use App\Enums\ApplyAttemptKind;
use App\Enums\MailboxMessageDirection;
use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Models\Listing;
use App\Models\MailboxIdentity;
use App\Models\MailboxMessage;
use App\Models\User;
use App\Services\Apply\HealApplicationsFromThankYouMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HealApplicationsFromThankYouMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_heals_confirmation_ambiguous_when_receipt_mail_matches(): void
    {
        $user = User::factory()->create();
        $mailbox = MailboxIdentity::factory()->ready()->for($user)->create();

        $listing = Listing::factory()->create([
            'company' => 'Rheinische Post Mediengruppe',
            'apply_url' => 'https://bewerben.rheinischepostmediengruppe.de/job',
            'url' => 'https://karriere.rheinischepostmediengruppe.de/jobs/x',
        ]);

        $application = Application::factory()->for($user)->for($listing)->create([
            'status' => ApplicationStatus::Paused,
        ]);

        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'confirmation_ambiguous',
            'form_plan' => [
                'submit_clicked' => true,
                'funnel' => ['reached' => ['landing', 'form_ready', 'submitted']],
            ],
        ]);

        MailboxMessage::query()->create([
            'mailbox_identity_id' => $mailbox->id,
            'provider_message_id' => 'msg-receipt-1',
            'direction' => MailboxMessageDirection::Inbound,
            'from_address' => 'bewerbung@rheinische-post.de',
            'to_address' => $mailbox->address,
            'subject' => 'Eingangsbestätigung Bewerbung',
            'body_text' => 'Vielen Dank für Ihre Bewerbung.',
            'received_at' => now(),
        ]);

        $result = app(HealApplicationsFromThankYouMail::class)->forMailbox($mailbox->fresh());

        $this->assertSame(1, $result['healed']);
        $application->refresh();
        $this->assertSame(ApplicationStatus::Submitted, $application->status);
        $latest = $application->applyAttempts()->orderByDesc('id')->first();
        $this->assertSame(ApplyAttemptKind::Success, $latest->kind);
        $this->assertNull($latest->stop_reason);
        $this->assertStringContainsString('mailbox:', (string) $latest->confirmation_reference);
        $this->assertSame('mailbox', $latest->form_plan['confirmation']['method'] ?? null);
    }

    public function test_does_not_heal_ba_registrierung(): void
    {
        $user = User::factory()->create();
        $mailbox = MailboxIdentity::factory()->ready()->for($user)->create();

        $listing = Listing::factory()->create([
            'company' => 'Bundesagentur',
            'apply_url' => 'https://recruiting.arbeitsagentur.de/job',
        ]);

        $application = Application::factory()->for($user)->for($listing)->create([
            'status' => ApplicationStatus::Applying,
        ]);

        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'confirmation_ambiguous',
            'form_plan' => ['submit_clicked' => true],
        ]);

        MailboxMessage::query()->create([
            'mailbox_identity_id' => $mailbox->id,
            'provider_message_id' => 'msg-reg-1',
            'direction' => MailboxMessageDirection::Inbound,
            'from_address' => 'hr-infoservice@arbeitsagentur.de',
            'to_address' => $mailbox->address,
            'subject' => 'Registrierung im Bewerberportal der Bundesagentur',
            'body_text' => 'Bitte bestätigen Sie Ihre Registrierung.',
            'received_at' => now(),
        ]);

        $result = app(HealApplicationsFromThankYouMail::class)->forMailbox($mailbox->fresh());

        $this->assertSame(0, $result['healed']);
        $application->refresh();
        $this->assertSame(ApplicationStatus::Applying, $application->status);
    }

    public function test_does_not_heal_without_submit_clicked(): void
    {
        $user = User::factory()->create();
        $mailbox = MailboxIdentity::factory()->ready()->for($user)->create();

        $listing = Listing::factory()->create([
            'company' => 'Example GmbH',
            'apply_url' => 'https://karriere.example.test/apply',
        ]);

        $application = Application::factory()->for($user)->for($listing)->create([
            'status' => ApplicationStatus::Paused,
        ]);

        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'form_still_open',
            'form_plan' => ['submit_clicked' => false],
        ]);

        MailboxMessage::query()->create([
            'mailbox_identity_id' => $mailbox->id,
            'provider_message_id' => 'msg-x',
            'direction' => MailboxMessageDirection::Inbound,
            'from_address' => 'hr@example.test',
            'to_address' => $mailbox->address,
            'subject' => 'Eingangsbestätigung Bewerbung',
            'body_text' => 'Wir haben Ihre Bewerbung erhalten.',
            'received_at' => now(),
        ]);

        $result = app(HealApplicationsFromThankYouMail::class)->forMailbox($mailbox->fresh());
        $this->assertSame(0, $result['healed']);
    }
}
