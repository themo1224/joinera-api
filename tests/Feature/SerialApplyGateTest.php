<?php

namespace Tests\Feature;

use App\Contracts\PdfRenderer;
use App\Enums\ApplicationStatus;
use App\Enums\ApplyAttemptKind;
use App\Enums\ApprovalStatus;
use App\Jobs\PrepareApplicationDocsJob;
use App\Jobs\SubmitApplicationJob;
use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Models\CvAsset;
use App\Models\DocArtifact;
use App\Models\Listing;
use App\Models\MailboxIdentity;
use App\Models\Profile;
use App\Models\User;
use App\Services\Apply\AdvanceSerialApplyQueue;
use App\Services\Apply\ApplyInFlightGate;
use App\Services\Apply\ReclaimExcessInFlightApplications;
use App\Services\Docs\FakePdfRenderer;
use App\Services\Docs\PrepareApplicationDocuments;
use App\Services\RetryApplyApplication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SerialApplyGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Bus::fake([SubmitApplicationJob::class]);
        config([
            'joinera.apply.max_in_flight' => 1,
            'joinera.apply.in_flight_defer_seconds' => 60,
            'joinera.docs.disk' => 'local',
            'joinera.docs.regenerate_max_per_hour' => 5,
            'joinera.queues.docs' => 'docs',
            'joinera.queues.apply' => 'apply',
            'joinera.ai.driver' => 'fake',
        ]);
        $this->app->instance(PdfRenderer::class, new FakePdfRenderer);
    }

    public function test_second_prepare_stays_queued_while_one_is_applying(): void
    {
        $first = $this->makeQueuedApplication(industry: 'IT', category: 'IT');
        $second = $this->makeQueuedApplication(industry: 'IT', category: 'IT');

        app(PrepareApplicationDocuments::class)->handle($first->id);

        $first->refresh();
        $this->assertSame(ApplicationStatus::Applying, $first->status);

        app(PrepareApplicationDocuments::class)->handle($second->id);

        $second->refresh();
        $this->assertSame(ApplicationStatus::Queued, $second->status);
        $this->assertSame(1, app(ApplyInFlightGate::class)->countInFlight());
    }

    public function test_advance_starts_next_queued_after_submitted(): void
    {
        Bus::fake([PrepareApplicationDocsJob::class, SubmitApplicationJob::class]);

        Application::factory()->submitted()->create();
        $second = Application::factory()->queued()->create();
        DocArtifact::factory()->cv()->create(['application_id' => $second->id]);
        DocArtifact::factory()->cover()->create(['application_id' => $second->id]);

        $this->assertSame(0, app(ApplyInFlightGate::class)->countInFlight());

        $result = app(AdvanceSerialApplyQueue::class)->handle();

        $this->assertTrue($result['advanced']);
        $this->assertSame($second->id, $result['application_id']);
        $this->assertSame('submit', $result['action']);
        $this->assertSame(ApplicationStatus::Applying, $second->fresh()->status);
        Bus::assertDispatched(SubmitApplicationJob::class);
    }

    public function test_advance_noop_while_slot_busy(): void
    {
        Bus::fake([PrepareApplicationDocsJob::class, SubmitApplicationJob::class]);

        Application::factory()->applying()->create();
        Application::factory()->queued()->create();

        $result = app(AdvanceSerialApplyQueue::class)->handle();

        $this->assertFalse($result['advanced']);
        Bus::assertNotDispatched(SubmitApplicationJob::class);
        Bus::assertNotDispatched(PrepareApplicationDocsJob::class);
    }

    public function test_retry_refused_while_another_application_is_applying(): void
    {
        Bus::fake([SubmitApplicationJob::class]);

        Application::factory()->applying()->create();
        $paused = $this->makeRetryablePausedApplication();

        $result = app(RetryApplyApplication::class)->handle($paused);

        $this->assertFalse($result['ok']);
        $this->assertSame(ApplyInFlightGate::DENY_CODE, $result['code']);
        $this->assertSame(ApplicationStatus::Paused, $paused->fresh()->status);
        Bus::assertNotDispatched(SubmitApplicationJob::class);
    }

    public function test_reclaim_excess_demotes_surplus_applying_to_queued(): void
    {
        $keep = Application::factory()->applying()->create();
        ApplyAttempt::factory()->create([
            'application_id' => $keep->id,
            'kind' => null,
        ]);

        $extraA = Application::factory()->applying()->create();
        $extraB = Application::factory()->preparingDocs()->create();

        $result = app(ReclaimExcessInFlightApplications::class)->handle();

        $this->assertSame([$keep->id], $result['kept']);
        $this->assertEqualsCanonicalizing([$extraA->id, $extraB->id], $result['demoted']);
        $this->assertSame(ApplicationStatus::Applying, $keep->fresh()->status);
        $this->assertSame(ApplicationStatus::Queued, $extraA->fresh()->status);
        $this->assertSame(ApplicationStatus::Queued, $extraB->fresh()->status);
        $this->assertSame(1, app(ApplyInFlightGate::class)->countInFlight());
    }

    public function test_artisan_reclaim_excess_command(): void
    {
        Application::factory()->applying()->create();
        Application::factory()->applying()->create();

        $exit = Artisan::call('apply:reclaim-excess-in-flight');

        $this->assertSame(0, $exit);
        $this->assertSame(1, Application::query()->where('status', ApplicationStatus::Applying)->count());
        $this->assertSame(1, Application::query()->where('status', ApplicationStatus::Queued)->count());
    }

    public function test_submit_job_defers_without_claim_when_gate_busy(): void
    {
        Bus::fake([SubmitApplicationJob::class]);

        Application::factory()->applying()->create();
        $queued = Application::factory()->queued()->create();

        $job = new SubmitApplicationJob($queued->id);
        $job->handle(
            app(\App\Services\ClaimApplyingApplication::class),
            app(\App\Services\AssertApplicationDocsReadyForModeB::class),
            app(\App\Contracts\ModeBSubmitAfterDocsReady::class),
            app(\App\Services\Apply\ApplySlotLimiter::class),
            app(\App\Services\Apply\TransitionApplicationOnApplyOutcome::class),
            app(ApplyInFlightGate::class),
        );

        $this->assertSame(0, ApplyAttempt::query()->where('application_id', $queued->id)->count());
        Bus::assertDispatched(SubmitApplicationJob::class);
    }

    private function makeQueuedApplication(?string $industry, ?string $category): Application
    {
        $user = User::factory()->create();

        /** @var Profile $profile */
        $profile = $user->ensureProfile();
        $profile->fill([
            'industry' => $industry,
            'city' => 'Berlin',
            'province' => 'BE',
            'language' => 'de',
        ]);
        $profile->save();

        $path = 'cvs/'.$user->id.'/base.pdf';
        Storage::disk('local')->put($path, "%PDF-1.4\n%base-cv\n%%EOF\n");
        CvAsset::factory()->for($user)->create([
            'disk' => 'local',
            'path' => $path,
            'mime' => 'application/pdf',
            'size' => 32,
        ]);

        $listing = Listing::factory()->create([
            'category' => $category,
            'title' => 'Test Stelle',
            'company' => 'Firma GmbH',
            'description' => 'Beschreibung der Stelle',
            'country' => 'DE',
        ]);

        return Application::factory()
            ->for($user)
            ->for($listing)
            ->queued()
            ->create([
                'site' => (string) $listing->source,
            ]);
    }

    private function makeRetryablePausedApplication(): Application
    {
        $approver = User::factory()->staff()->create();
        $applicant = User::factory()->create();

        /** @var Profile $profile */
        $profile = $applicant->ensureProfile();
        $profile->fill([
            'industry' => ['IT'],
            'language' => 'de',
            'education' => 'Abitur',
            'desired_path' => 'ausbildung',
        ]);
        $profile->approval = ApprovalStatus::Approved;
        $profile->approved_by = $approver->id;
        $profile->approved_at = now();
        $profile->save();

        MailboxIdentity::factory()->ready()->for($applicant)->create();

        $listing = Listing::factory()->forSource('azubiyo')->create([
            'url' => 'https://www.azubiyo.de/stellen/retry',
            'apply_url' => 'https://karriere.firma.example.test/retry/apply',
        ]);

        $application = Application::factory()
            ->for($applicant)
            ->for($listing)
            ->paused()
            ->create([
                'site' => $listing->source,
                'docs_failure_code' => null,
            ]);

        DocArtifact::factory()->cv()->create(['application_id' => $application->id]);
        DocArtifact::factory()->cover()->create(['application_id' => $application->id]);

        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Challenge,
            'stop_reason' => 'captcha',
        ]);

        return $application;
    }
}
