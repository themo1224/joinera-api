<?php

namespace Tests\Feature;

use App\Contracts\ModeBBrowserPort;
use App\Enums\ApplicationStatus;
use App\Enums\ApprovalStatus;
use App\Enums\DocArtifactKind;
use App\Enums\DocGenerationRule;
use App\Jobs\SubmitApplicationJob;
use App\Models\Application;
use App\Models\ApplicationDocSend;
use App\Models\DocArtifact;
use App\Models\Listing;
use App\Models\MailboxIdentity;
use App\Models\Profile;
use App\Models\User;
use App\Services\Apply\ModeBBrowserResult;
use App\Services\Docs\StoreDocArtifact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ApplicationDocSendSnapshotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config([
            'joinera.docs.disk' => 'local',
            'joinera.queues.apply' => 'apply',
            'joinera.ai.driver' => 'fake',
        ]);
    }

    public function test_successful_submit_snapshots_cv_and_cover(): void
    {
        $this->app->instance(ModeBBrowserPort::class, new class implements ModeBBrowserPort
        {
            public function submit(int $userId, string $siteId, int $applicationId): ModeBBrowserResult
            {
                return ModeBBrowserResult::success('confirm-snap-1', [
                    'version' => 1,
                    'ready' => true,
                    'fill' => ['attached' => ['lebenslauf', 'anschreiben']],
                ]);
            }
        });

        $application = $this->makeReadyApplicationWithPdfArtifacts();

        $this->app->call([new SubmitApplicationJob($application->id), 'handle']);

        $application->refresh();
        $this->assertSame(ApplicationStatus::Submitted, $application->status);

        $send = ApplicationDocSend::query()->where('application_id', $application->id)->first();
        $this->assertNotNull($send);
        $this->assertSame('Acme Ausbildung', $send->company);
        $this->assertSame('Fachinformatiker', $send->listing_title);
        $this->assertNotNull($send->cv_path);
        $this->assertNotNull($send->cover_path);
        $this->assertTrue(Storage::disk('local')->exists((string) $send->cv_path));
        $this->assertTrue(Storage::disk('local')->exists((string) $send->cover_path));
        $this->assertStringStartsWith('%PDF', (string) Storage::disk('local')->get((string) $send->cv_path));
    }

    public function test_regenerate_after_submit_does_not_change_prior_send(): void
    {
        $this->app->instance(ModeBBrowserPort::class, new class implements ModeBBrowserPort
        {
            public function submit(int $userId, string $siteId, int $applicationId): ModeBBrowserResult
            {
                return ModeBBrowserResult::success('confirm-snap-2');
            }
        });

        $application = $this->makeReadyApplicationWithPdfArtifacts();
        $this->app->call([new SubmitApplicationJob($application->id), 'handle']);

        $send = ApplicationDocSend::query()->where('application_id', $application->id)->firstOrFail();
        $frozenCv = (string) Storage::disk('local')->get((string) $send->cv_path);

        $store = $this->app->make(StoreDocArtifact::class);
        $store->handle(
            $application,
            DocArtifactKind::Cv,
            DocGenerationRule::CvAndCover,
            "%PDF-1.4\n%replaced-after-send\n%%EOF\n",
            cacheHit: false,
            sidecarText: 'new about',
        );

        $send->refresh();
        $this->assertSame($frozenCv, Storage::disk('local')->get((string) $send->cv_path));
        $this->assertStringNotContainsString(
            'replaced-after-send',
            (string) Storage::disk('local')->get((string) $send->cv_path),
        );
        $this->assertSame(1, ApplicationDocSend::query()->where('application_id', $application->id)->count());
    }

    public function test_missing_artifact_files_still_submit_with_empty_paths(): void
    {
        $this->app->instance(ModeBBrowserPort::class, new class implements ModeBBrowserPort
        {
            public function submit(int $userId, string $siteId, int $applicationId): ModeBBrowserResult
            {
                return ModeBBrowserResult::success('confirm-snap-3');
            }
        });

        $application = $this->makeReadyApplicationWithPdfArtifacts();
        foreach (DocArtifact::query()->where('application_id', $application->id)->get() as $artifact) {
            Storage::disk($artifact->disk)->delete($artifact->path);
        }

        $this->app->call([new SubmitApplicationJob($application->id), 'handle']);

        $application->refresh();
        $this->assertSame(ApplicationStatus::Submitted, $application->status);

        $send = ApplicationDocSend::query()->where('application_id', $application->id)->first();
        $this->assertNotNull($send);
        $this->assertNull($send->cv_path);
        $this->assertNull($send->cover_path);
    }

    private function makeReadyApplicationWithPdfArtifacts(): Application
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
            'title' => 'Fachinformatiker',
            'company' => 'Acme Ausbildung',
            'url' => 'https://www.azubiyo.de/stellen/snap',
            'apply_url' => 'https://karriere.firma.example.test/snap/apply',
        ]);

        $application = Application::factory()
            ->for($applicant)
            ->for($listing)
            ->create([
                'site' => $listing->source,
                'status' => ApplicationStatus::Applying,
                'docs_failure_code' => null,
            ]);

        foreach ([DocArtifactKind::Cv, DocArtifactKind::Cover] as $kind) {
            $path = sprintf('docs/%d/%s.pdf', $application->id, $kind->value);
            Storage::disk('local')->put($path, "%PDF-1.4\n%".$kind->value."-live\n%%EOF\n");
            DocArtifact::factory()->create([
                'application_id' => $application->id,
                'kind' => $kind,
                'disk' => 'local',
                'path' => $path,
                'mime' => 'application/pdf',
                'size' => 32,
            ]);
        }

        return $application;
    }
}
