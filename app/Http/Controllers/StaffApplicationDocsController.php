<?php

namespace App\Http\Controllers;

use App\Enums\ApplicationStatus;
use App\Enums\DocArtifactKind;
use App\Jobs\PrepareApplicationDocsJob;
use App\Models\Application;
use App\Models\ApplicationDocSend;
use App\Models\DocArtifact;
use App\Services\Docs\PrepareApplicationDocuments;
use App\Services\Docs\UpdateApplicationDocText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StaffApplicationDocsController extends Controller
{
    public function __construct(
        private readonly PrepareApplicationDocuments $prepareDocuments,
        private readonly UpdateApplicationDocText $updateDocText,
    ) {}

    public function download(Application $application, string $kind, Request $request): StreamedResponse|JsonResponse
    {
        $artifactKind = DocArtifactKind::tryFrom($kind);
        if ($artifactKind === null) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        $artifact = DocArtifact::query()
            ->where('application_id', $application->id)
            ->where('kind', $artifactKind)
            ->first();

        if ($artifact === null || ! Storage::disk($artifact->disk)->exists($artifact->path)) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        $filename = sprintf('application-%d-%s.pdf', $application->id, $artifactKind->value);
        $inline = $request->boolean('inline');
        $disposition = $inline ? 'inline' : 'attachment';

        return Storage::disk($artifact->disk)->response(
            $artifact->path,
            $filename,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
            ],
        );
    }

    public function showText(Application $application, string $kind): JsonResponse
    {
        $artifactKind = DocArtifactKind::tryFrom($kind);
        if ($artifactKind === null) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        $result = $this->updateDocText->read($application, $artifactKind);
        if (! $result['ok']) {
            return response()->json([
                'code' => $result['code'],
                'message' => $result['message'],
            ], $result['status']);
        }

        return response()->json([
            'success' => true,
            'kind' => $artifactKind->value,
            'text' => $result['text'],
            'editable' => $result['editable'],
            'rule' => $result['rule'],
            'cacheHit' => $result['cacheHit'],
            'source' => $result['source'],
        ]);
    }

    public function updateText(Application $application, string $kind, Request $request): JsonResponse
    {
        $artifactKind = DocArtifactKind::tryFrom($kind);
        if ($artifactKind === null) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        $text = $request->input('text');
        if (! is_string($text)) {
            return response()->json([
                'code' => 'validation_error',
                'message' => 'Text is required.',
            ], 422);
        }

        $result = $this->updateDocText->handle($application, $artifactKind, $text);
        if (! $result['ok']) {
            return response()->json([
                'code' => $result['code'],
                'message' => $result['message'],
            ], $result['status']);
        }

        return response()->json([
            'success' => true,
            'kind' => $artifactKind->value,
            'applicationId' => $application->id,
            'size' => $result['artifact']->size,
        ]);
    }

    public function listSends(Application $application): JsonResponse
    {
        $sends = ApplicationDocSend::query()
            ->where('application_id', $application->id)
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->get()
            ->map(static function (ApplicationDocSend $send): array {
                return [
                    'id' => $send->id,
                    'applicationId' => $send->application_id,
                    'applyAttemptId' => $send->apply_attempt_id,
                    'listingTitle' => $send->listing_title,
                    'company' => $send->company,
                    'site' => $send->site,
                    'sentAt' => $send->sent_at?->toISOString(),
                    'hasCv' => is_string($send->cv_path) && $send->cv_path !== '',
                    'hasCover' => is_string($send->cover_path) && $send->cover_path !== '',
                ];
            })
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'sends' => $sends,
        ]);
    }

    public function downloadSend(
        Application $application,
        ApplicationDocSend $send,
        string $kind,
        Request $request,
    ): StreamedResponse|JsonResponse {
        if ((int) $send->application_id !== (int) $application->id) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        $artifactKind = DocArtifactKind::tryFrom($kind);
        if ($artifactKind === null) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        if ($artifactKind === DocArtifactKind::Cv) {
            $disk = $send->cv_disk;
            $path = $send->cv_path;
        } else {
            $disk = $send->cover_disk;
            $path = $send->cover_path;
        }

        if (! is_string($disk) || $disk === '' || ! is_string($path) || $path === '' || ! Storage::disk($disk)->exists($path)) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        $filename = sprintf('application-%d-send-%d-%s.pdf', $application->id, $send->id, $artifactKind->value);
        $inline = $request->boolean('inline');
        $disposition = $inline ? 'inline' : 'attachment';

        return Storage::disk($disk)->response(
            $path,
            $filename,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
            ],
        );
    }

    public function generate(Application $application): JsonResponse
    {
        if (! in_array($application->status, [
            ApplicationStatus::Queued,
            ApplicationStatus::PreparingDocs,
            ApplicationStatus::Applying,
            ApplicationStatus::Paused,
        ], true)) {
            return response()->json([
                'code' => 'docs_generate_not_allowed',
                'message' => 'Documents cannot be generated for this application status.',
            ], 409);
        }

        if ($this->prepareDocuments->isRateLimited($application->id)) {
            return response()->json([
                'code' => 'docs_rate_limited',
                'message' => 'Document generation rate limit reached for this application.',
            ], 409);
        }

        // force=true so Queued / PreparingDocs / Applying can all re-run from Admin.
        PrepareApplicationDocsJob::dispatch($application->id, force: true);

        return response()->json([
            'success' => true,
            'applicationId' => $application->id,
        ], 202);
    }
}
