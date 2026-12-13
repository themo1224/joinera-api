<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\ApplyAttemptKind;
use App\Enums\ApprovalStatus;
use App\Enums\SiteIdentityState;
use App\Jobs\SubmitApplicationJob;
use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Models\DocArtifact;
use App\Models\Listing;
use App\Models\MailboxIdentity;
use App\Models\Profile;
use App\Models\SiteIdentity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BulkRetryApplicationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'joinera.queues.apply' => 'apply',
        ]);
    }

    public function test_staff_bulk_retry_queues_matching_paused_applications(): void
    {
        Queue::fake([SubmitApplicationJob::class]);

        $staff = User::factory()->staff()->create();

        $matchOne = $this->makeRetryableApplication(status: ApplicationStatus::Paused);
        ApplyAttempt::factory()->retryable('form_still_open:empty_selects')->create([
            'application_id' => $matchOne->id,
        ]);

        $matchTwo = $this->makeRetryableApplication(status: ApplicationStatus::Paused);
        ApplyAttempt::factory()->retryable('form_still_open:missing_required')->create([
            'application_id' => $matchTwo->id,
        ]);

        $otherReason = $this->makeRetryableApplication(status: ApplicationStatus::Paused);
        ApplyAttempt::factory()->retryable('login_timeout')->create([
            'application_id' => $otherReason->id,
        ]);

        $response = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/applications/bulk-retry-apply', [
                'stopReason' => 'form_still_open',
            ])
            ->assertStatus(202)
            ->assertJsonPath('success', true);

        $queued = collect($response->json('queued'));
        $failed = collect($response->json('failed'));

        // Global MAX_IN_FLIGHT=1: only the first matching retry may start; the rest stay paused.
        $this->assertCount(1, $queued);
        $this->assertTrue($queued->contains($matchOne->id) || $queued->contains($matchTwo->id));
        $this->assertFalse($queued->contains($otherReason->id));
        $this->assertTrue(
            $failed->contains(fn (array $row): bool => ($row['code'] ?? null) === 'serial_apply_busy')
        );

        Queue::assertPushed(SubmitApplicationJob::class, 1);
    }

    public function test_bulk_retry_skips_applications_with_wrong_stop_reason(): void
    {
        Queue::fake([SubmitApplicationJob::class]);

        $staff = User::factory()->staff()->create();

        $application = $this->makeRetryableApplication(status: ApplicationStatus::Applying);
        ApplyAttempt::factory()->retryable('captcha')->create([
            'application_id' => $application->id,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/applications/bulk-retry-apply', [
                'stopReason' => 'form_still_open',
            ])
            ->assertStatus(202)
            ->assertJsonPath('queued', [])
            ->assertJsonPath('failed', []);

        Queue::assertNothingPushed();
    }

    public function test_bulk_retry_requires_staff(): void
    {
        Queue::fake([SubmitApplicationJob::class]);

        $candidate = User::factory()->create();
        $application = $this->makeRetryableApplication(owner: $candidate, status: ApplicationStatus::Paused);
        ApplyAttempt::factory()->retryable('form_still_open')->create([
            'application_id' => $application->id,
        ]);

        $this->actingAs($candidate, 'sanctum')
            ->postJson('/api/v1/applications/bulk-retry-apply', [
                'stopReason' => 'form_still_open',
            ])
            ->assertForbidden();

        Queue::assertNothingPushed();
    }

    private function makeRetryableApplication(
        ?User $owner = null,
        ApplicationStatus $status = ApplicationStatus::Applying,
        bool $approved = true,
        bool $withSiteIdentity = true,
    ): Application {
        $approver = User::factory()->staff()->create();
        $applicant = $owner ?? User::factory()->create();

        /** @var Profile $profile */
        $profile = $applicant->ensureProfile();
        $profile->fill([
            'industry' => ['IT'],
            'language' => 'de',
            'education' => 'Abitur',
            'desired_path' => 'ausbildung',
        ]);
        if ($approved) {
            $profile->approval = ApprovalStatus::Approved;
            $profile->approved_by = $approver->id;
            $profile->approved_at = now();
        } else {
            $profile->approval = ApprovalStatus::Pending;
            $profile->approved_by = null;
            $profile->approved_at = null;
        }
        $profile->save();

        MailboxIdentity::factory()->ready()->for($applicant)->create();

        $listing = Listing::factory()->forSource('azubiyo')->create([
            'url' => 'https://www.azubiyo.de/stellen/bulk-retry',
            'apply_url' => 'https://karriere.firma.example.test/bulk-retry/apply',
        ]);

        if ($withSiteIdentity) {
            SiteIdentity::factory()
                ->for($applicant)
                ->healthy()
                ->create([
                    'site' => $listing->source,
                    'paused' => false,
                    'state' => SiteIdentityState::Healthy,
                ]);
        }

        $application = Application::factory()
            ->for($applicant)
            ->for($listing)
            ->create([
                'site' => $listing->source,
                'status' => $status,
                'docs_failure_code' => null,
            ]);

        DocArtifact::factory()->cv()->create(['application_id' => $application->id]);
        DocArtifact::factory()->cover()->create(['application_id' => $application->id]);

        return $application;
    }
}