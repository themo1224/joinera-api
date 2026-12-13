<?php

namespace App\Services\Docs;

use App\Contracts\PdfRenderer;
use App\Enums\ApplicationStatus;
use App\Enums\DocArtifactKind;
use App\Models\Application;
use App\Models\DocArtifact;
use Illuminate\Support\Facades\Storage;

/**
 * Staff edits cover / full CV body and re-renders PDF without calling the LLM.
 */
class UpdateApplicationDocText
{
    public function __construct(
        private readonly RenderCleanA4SplitHtml $renderHtml,
        private readonly PdfRenderer $pdfRenderer,
        private readonly StoreDocArtifact $storeArtifact,
        private readonly BuildCvBodyDraftFromProfile $cvBodyDraft,
    ) {}

    /**
     * @return array{ok: true, artifact: DocArtifact}|array{ok: false, code: string, status: int, message: string}
     */
    public function handle(Application $application, DocArtifactKind $kind, string $text): array
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return [
                'ok' => false,
                'code' => 'validation_error',
                'status' => 422,
                'message' => 'Text is required.',
            ];
        }

        if (! in_array($application->status, [
            ApplicationStatus::Queued,
            ApplicationStatus::PreparingDocs,
            ApplicationStatus::Applying,
            ApplicationStatus::Paused,
        ], true)) {
            return [
                'ok' => false,
                'code' => 'docs_edit_not_allowed',
                'status' => 409,
                'message' => 'Documents cannot be edited for this application status.',
            ];
        }

        /** @var DocArtifact|null $artifact */
        $artifact = DocArtifact::query()
            ->where('application_id', $application->id)
            ->where('kind', $kind)
            ->first();

        if ($artifact === null) {
            return [
                'ok' => false,
                'code' => 'not_found',
                'status' => 404,
                'message' => 'Not found.',
            ];
        }

        if ($kind === DocArtifactKind::Cv && $artifact->cache_hit) {
            return [
                'ok' => false,
                'code' => 'cv_text_not_editable',
                'status' => 409,
                'message' => 'Uploaded base CV cannot be text-edited. Replace the profile CV or regenerate docs.',
            ];
        }

        $application->loadMissing(['user.profile', 'user.profileDocumentAssets', 'listing']);
        $user = $application->user;
        $profile = $user?->profile;
        if ($user === null || $profile === null) {
            return [
                'ok' => false,
                'code' => 'profile_missing',
                'status' => 409,
                'message' => 'Applicant profile is required to re-render documents.',
            ];
        }

        $html = $kind === DocArtifactKind::Cover
            ? $this->renderHtml->cover($user, $profile, $trimmed, $application->listing)
            : $this->renderHtml->cvBody($user, $profile, $trimmed);

        $pdfBytes = $this->pdfRenderer->render($html);

        $stored = $this->storeArtifact->handle(
            $application,
            $kind,
            $artifact->rule,
            $pdfBytes,
            cacheHit: false,
            llm: null,
            sidecarText: $trimmed,
        );

        return [
            'ok' => true,
            'artifact' => $stored,
        ];
    }

    /**
     * @return array{ok: true, text: string, editable: bool, rule: string, cacheHit: bool, source: string}|array{ok: false, code: string, status: int, message: string}
     */
    public function read(Application $application, DocArtifactKind $kind): array
    {
        /** @var DocArtifact|null $artifact */
        $artifact = DocArtifact::query()
            ->where('application_id', $application->id)
            ->where('kind', $kind)
            ->first();

        if ($artifact === null) {
            return [
                'ok' => false,
                'code' => 'not_found',
                'status' => 404,
                'message' => 'Not found.',
            ];
        }

        $editable = ! ($kind === DocArtifactKind::Cv && $artifact->cache_hit);
        $text = '';
        $source = 'empty';
        $sidecar = $artifact->path.'.txt';
        if (Storage::disk($artifact->disk)->exists($sidecar)) {
            $raw = Storage::disk($artifact->disk)->get($sidecar);
            if (is_string($raw) && trim($raw) !== '') {
                $text = $raw;
                $source = 'sidecar';
            }
        }

        // Missing sidecar: seed a full CV draft from profile (not About-only).
        if ($text === '' && $editable && $kind === DocArtifactKind::Cv) {
            $application->loadMissing('user.profile');
            $profile = $application->user?->profile;
            if ($profile !== null) {
                $draft = $this->cvBodyDraft->handle($profile);
                if ($draft !== '') {
                    $text = $draft;
                    $source = 'profile';
                }
            }
        }

        return [
            'ok' => true,
            'text' => $text,
            'editable' => $editable,
            'rule' => $artifact->rule->value,
            'cacheHit' => (bool) $artifact->cache_hit,
            'source' => $source,
        ];
    }
}
