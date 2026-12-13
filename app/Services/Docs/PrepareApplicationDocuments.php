<?php

namespace App\Services\Docs;

use App\Contracts\PdfRenderer;
use App\Enums\ApplicationStatus;
use App\Enums\DocArtifactKind;
use App\Enums\DocGenerationRule;
use App\Enums\DocsFailureCode;
use App\Events\ApplicationStatusChanged;
use App\Exceptions\LlmRequestException;
use App\Exceptions\NonPdfOutputException;
use App\Jobs\SubmitApplicationJob;
use App\Models\Application;
use App\Models\CvAsset;
use App\Models\DocArtifact;
use App\Models\Listing;
use App\Models\Profile;
use App\Services\Apply\ApplyInFlightGate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Q20 preparing_docs: cover (+ CV when category differs) via LlmClient + PdfRenderer.
 *
 * Success leaves the application in {@see ApplicationStatus::Applying} with both
 * DocArtifact kinds. Mode B submit must require applying + null docs_failure_code
 * + cv/cover PDFs, and must not call the browser adapter on docs failures.
 */
class PrepareApplicationDocuments
{
    public function __construct(
        private readonly ResolveDocGenerationRule $resolveRule,
        private readonly GenerateCoverLetterText $generateCover,
        private readonly GenerateCvText $generateCv,
        private readonly RenderCleanA4SplitHtml $renderHtml,
        private readonly PdfRenderer $pdfRenderer,
        private readonly StoreDocArtifact $storeArtifact,
        private readonly BuildCvBodyDraftFromProfile $cvBodyDraft,
        private readonly ReadProfileMasterCvText $readMasterCvText,
    ) {}

    public function handle(int $applicationId, bool $force = false): void
    {
        $application = Application::query()->find($applicationId);
        if ($application === null) {
            // Typical when the job raced ahead of the queue-selected transaction commit.
            Log::warning('docs.prepare_missing_application', [
                'application_id' => $applicationId,
                'force' => $force,
            ]);

            return;
        }

        if (! $force && $this->isComplete($application)) {
            return;
        }

        // force=true also allows Queued/Paused so Staff can recover via Admin Generate docs.
        $allowed = $force
            ? [
                ApplicationStatus::Queued,
                ApplicationStatus::PreparingDocs,
                ApplicationStatus::Applying,
                ApplicationStatus::Paused,
            ]
            : [ApplicationStatus::Queued, ApplicationStatus::PreparingDocs];

        if (! in_array($application->status, $allowed, true)) {
            return;
        }

        $stayInPlace = $force && in_array($application->status, [
            ApplicationStatus::Applying,
            ApplicationStatus::Paused,
        ], true);

        // Defense in depth: do not leave queued → preparing_docs while another pipeline holds the slot.
        if (! $stayInPlace && $application->status === ApplicationStatus::Queued) {
            $gate = app(ApplyInFlightGate::class);
            if (! $gate->tryAcquire($application->id)) {
                Log::info('docs.prepare_deferred_serial_gate', [
                    'application_id' => $application->id,
                    'in_flight' => $gate->countInFlight(),
                    'max_in_flight' => $gate->maxInFlight(),
                ]);

                return;
            }
        }

        if (! $this->consumeRateLimit($application->id)) {
            $this->fail($application, DocsFailureCode::RateLimited);

            return;
        }

        if ($stayInPlace) {
            $this->clearFailureCode($application);
        } else {
            $this->markPreparing($application);
        }

        $application->loadMissing(['user.profile', 'user.cvAsset', 'user.profileDocumentAssets', 'listing']);
        $profile = $application->user?->profile;
        $listing = $application->listing;

        if ($listing === null || $profile === null) {
            $this->fail($application, DocsFailureCode::CategoryUnknown);

            return;
        }

        $rule = $this->resolveRule->handle($profile, $listing);
        // CategoryUnknown is retained on the enum for older failure rows; resolve no longer
        // returns it for empty category (interim CV+cover — PRD Q-Listing-Category).
        if ($rule === DocGenerationRule::CategoryUnknown) {
            $this->fail($application, DocsFailureCode::CategoryUnknown);

            return;
        }

        try {
            if ($rule === DocGenerationRule::CoverOnly) {
                $this->prepareCoverOnly($application, $profile, $listing);
            } else {
                $this->prepareCvAndCover($application, $profile, $listing);
            }
        } catch (NonPdfOutputException $exception) {
            Log::warning('docs.non_pdf', [
                'application_id' => $application->id,
                'message' => $exception->getMessage(),
            ]);
            $this->discardArtifacts($application);
            $this->fail($application, DocsFailureCode::NonPdf);

            return;
        } catch (LlmRequestException $exception) {
            Log::warning('docs.llm_failed', [
                'application_id' => $application->id,
                'message' => $exception->getMessage(),
            ]);
            $this->discardArtifacts($application);
            $this->fail($application, DocsFailureCode::LlmFailed);

            throw $exception;
        }

        $application->refresh();
        if ($application->docs_failure_code !== null) {
            return;
        }

        if (! $this->hasBothArtifacts($application)) {
            return;
        }

        if ($stayInPlace) {
            $this->clearFailureCode($application);

            return;
        }

        $this->markApplying($application);

        $application->refresh();
        if (
            $application->status === ApplicationStatus::Applying
            && $application->docs_failure_code === null
        ) {
            SubmitApplicationJob::dispatch($application->id);
        }
    }

    /**
     * True when another prepare would exceed the per-application hourly cap.
     */
    public function isRateLimited(int $applicationId): bool
    {
        $max = (int) config('joinera.docs.regenerate_max_per_hour', 3);
        $key = 'docs:prepare:'.$applicationId;
        $count = (int) Cache::get($key, 0);

        return $count >= $max;
    }

    private function prepareCoverOnly(Application $application, Profile $profile, Listing $listing): void
    {
        // Prefer the same styled Clean A4 master/profile CV the profile page previews.
        if ($this->prepareFromMasterCv($application, $profile, $listing, DocGenerationRule::CoverOnly)) {
            return;
        }

        $cvAsset = $application->user?->cvAsset;
        $pdfBytes = $this->readBaseCvPdf($cvAsset);
        if ($pdfBytes === null) {
            // No profile CV body and no upload — generate Lebenslauf + Anschreiben.
            $this->prepareCvAndCover($application, $profile, $listing);

            return;
        }

        // Last resort only: no stored/draft master CV text available yet.
        $this->storeArtifact->handle(
            $application,
            DocArtifactKind::Cv,
            DocGenerationRule::CoverOnly,
            $pdfBytes,
            cacheHit: true,
        );

        $cover = $this->generateCover->handle($profile, $listing);
        if ($cover->text === '') {
            $this->discardArtifacts($application);
            $this->fail($application, DocsFailureCode::LlmEmpty);

            return;
        }

        $user = $application->user;
        if ($user === null) {
            $this->discardArtifacts($application);
            $this->fail($application, DocsFailureCode::LlmEmpty);

            return;
        }

        $html = $this->renderHtml->cover($user, $profile, $cover->text, $listing);
        $coverPdf = $this->pdfRenderer->render($html);

        $this->storeArtifact->handle(
            $application,
            DocArtifactKind::Cover,
            DocGenerationRule::CoverOnly,
            $coverPdf,
            cacheHit: false,
            llm: $cover,
        );
    }

    private function prepareCvAndCover(Application $application, Profile $profile, Listing $listing): void
    {
        if ($this->prepareFromMasterCv($application, $profile, $listing, DocGenerationRule::CvAndCover)) {
            return;
        }

        $user = $application->user;
        if ($user === null) {
            $this->fail($application, DocsFailureCode::LlmEmpty);

            return;
        }

        $cv = $this->generateCv->handle($profile, $listing);
        if ($cv->text === '') {
            $this->fail($application, DocsFailureCode::LlmEmpty);

            return;
        }

        $cover = $this->generateCover->handle($profile, $listing);
        if ($cover->text === '') {
            $this->fail($application, DocsFailureCode::LlmEmpty);

            return;
        }

        // Same single-column Clean A4 layout as profile PDF preview (not two-column cv()).
        $cvSidecar = $this->cvBodyDraft->handle($profile, $cv->text);
        if ($cvSidecar === '') {
            $cvSidecar = $cv->text;
        }

        $cvPdf = $this->pdfRenderer->render(
            $this->renderHtml->cvBody($user, $profile, $cvSidecar),
        );
        $coverPdf = $this->pdfRenderer->render(
            $this->renderHtml->cover($user, $profile, $cover->text, $listing),
        );

        $this->storeArtifact->handle(
            $application,
            DocArtifactKind::Cv,
            DocGenerationRule::CvAndCover,
            $cvPdf,
            cacheHit: false,
            llm: $cv,
            sidecarText: $cvSidecar,
        );
        $this->storeArtifact->handle(
            $application,
            DocArtifactKind::Cover,
            DocGenerationRule::CvAndCover,
            $coverPdf,
            cacheHit: false,
            llm: $cover,
        );
    }

    /**
     * Prefer the same CV body the profile page previews: stored master, else profile draft.
     * Always render with {@see RenderCleanA4SplitHtml::cvBody()} (styled single-column).
     *
     * @return bool true when styled profile CV was used (caller should return)
     */
    private function prepareFromMasterCv(
        Application $application,
        Profile $profile,
        Listing $listing,
        DocGenerationRule $rule,
    ): bool {
        $master = trim($this->readMasterCvText->handle($profile)['text']);
        if ($master === '') {
            return false;
        }

        $user = $application->user;
        if ($user === null) {
            $this->fail($application, DocsFailureCode::LlmEmpty);

            return true;
        }

        $cover = $this->generateCover->handle($profile, $listing);
        if ($cover->text === '') {
            $this->fail($application, DocsFailureCode::LlmEmpty);

            return true;
        }

        $cvPdf = $this->pdfRenderer->render(
            $this->renderHtml->cvBody($user, $profile, $master),
        );
        $coverPdf = $this->pdfRenderer->render(
            $this->renderHtml->cover($user, $profile, $cover->text, $listing),
        );

        $this->storeArtifact->handle(
            $application,
            DocArtifactKind::Cv,
            $rule,
            $cvPdf,
            cacheHit: false,
            llm: null,
            sidecarText: $master,
        );
        $this->storeArtifact->handle(
            $application,
            DocArtifactKind::Cover,
            $rule,
            $coverPdf,
            cacheHit: false,
            llm: $cover,
        );

        return true;
    }

    private function readBaseCvPdf(?CvAsset $cvAsset): ?string
    {
        if ($cvAsset === null) {
            return null;
        }

        if (! str_contains(strtolower((string) $cvAsset->mime), 'pdf')) {
            return null;
        }

        if (! Storage::disk($cvAsset->disk)->exists($cvAsset->path)) {
            return null;
        }

        $bytes = Storage::disk($cvAsset->disk)->get($cvAsset->path);
        if (! is_string($bytes) || ! str_starts_with($bytes, '%PDF')) {
            return null;
        }

        return $bytes;
    }

    private function markPreparing(Application $application): void
    {
        DB::transaction(function () use ($application): void {
            /** @var Application $locked */
            $locked = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === ApplicationStatus::Queued) {
                $from = $locked->status->value;
                $locked->status = ApplicationStatus::PreparingDocs;
                $locked->docs_failure_code = null;
                $locked->save();

                ApplicationStatusChanged::dispatch(
                    $locked->id,
                    $from,
                    ApplicationStatus::PreparingDocs->value,
                );
            } elseif ($locked->status === ApplicationStatus::PreparingDocs) {
                $locked->docs_failure_code = null;
                $locked->save();
            }

            $application->refresh();
        });
    }

    private function markApplying(Application $application): void
    {
        DB::transaction(function () use ($application): void {
            /** @var Application $locked */
            $locked = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ApplicationStatus::PreparingDocs) {
                return;
            }

            $from = $locked->status->value;
            $locked->status = ApplicationStatus::Applying;
            $locked->docs_failure_code = null;
            $locked->save();

            ApplicationStatusChanged::dispatch(
                $locked->id,
                $from,
                ApplicationStatus::Applying->value,
            );

            $application->refresh();
        });
    }

    private function clearFailureCode(Application $application): void
    {
        if ($application->docs_failure_code === null) {
            return;
        }

        $application->docs_failure_code = null;
        $application->save();
    }

    private function fail(Application $application, DocsFailureCode $code): void
    {
        $application->docs_failure_code = $code->value;
        if ($application->status === ApplicationStatus::Queued) {
            $from = $application->status->value;
            $application->status = ApplicationStatus::PreparingDocs;
            $application->save();
            ApplicationStatusChanged::dispatch(
                $application->id,
                $from,
                ApplicationStatus::PreparingDocs->value,
            );
        } else {
            $application->save();
        }
    }

    private function isComplete(Application $application): bool
    {
        return $application->status === ApplicationStatus::Applying
            && $this->hasBothArtifacts($application);
    }

    private function hasBothArtifacts(Application $application): bool
    {
        $kinds = DocArtifact::query()
            ->where('application_id', $application->id)
            ->pluck('kind')
            ->map(fn ($kind) => $kind instanceof DocArtifactKind ? $kind->value : (string) $kind)
            ->all();

        return in_array(DocArtifactKind::Cv->value, $kinds, true)
            && in_array(DocArtifactKind::Cover->value, $kinds, true);
    }

    private function discardArtifacts(Application $application): void
    {
        $artifacts = DocArtifact::query()
            ->where('application_id', $application->id)
            ->get();

        foreach ($artifacts as $artifact) {
            Storage::disk($artifact->disk)->delete($artifact->path);
            Storage::disk($artifact->disk)->delete($artifact->path.'.txt');
            $artifact->delete();
        }
    }

    private function consumeRateLimit(int $applicationId): bool
    {
        $max = (int) config('joinera.docs.regenerate_max_per_hour', 3);
        $key = 'docs:prepare:'.$applicationId;
        $count = (int) Cache::get($key, 0);

        if ($count >= $max) {
            return false;
        }

        if ($count === 0) {
            Cache::put($key, 1, now()->addHour());
        } else {
            Cache::increment($key);
        }

        return true;
    }
}
