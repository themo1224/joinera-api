<?php

namespace App\Services\Docs;

use App\Enums\DocArtifactKind;
use App\Models\Application;
use App\Models\ApplicationDocSend;
use App\Models\ApplyAttempt;
use App\Models\DocArtifact;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Freeze the CV/cover PDFs that were current when an application was submitted.
 * Failures are logged only — never block the submit path.
 */
class SnapshotApplicationDocsForSend
{
    public function handle(Application $application, ?ApplyAttempt $attempt = null): ?ApplicationDocSend
    {
        try {
            $application->loadMissing(['listing', 'docArtifacts']);

            $cv = $application->docArtifacts->first(
                static fn (DocArtifact $a): bool => $a->kind === DocArtifactKind::Cv,
            );
            $cover = $application->docArtifacts->first(
                static fn (DocArtifact $a): bool => $a->kind === DocArtifactKind::Cover,
            );

            $disk = (string) config('joinera.docs.disk', 'local');
            $send = new ApplicationDocSend([
                'application_id' => $application->id,
                'apply_attempt_id' => $attempt?->id,
                'listing_title' => $application->listing?->title,
                'company' => $application->listing?->company,
                'site' => (string) $application->site,
                'sent_at' => now(),
            ]);

            // Persist first to get an id for the path namespace.
            $send->save();

            $prefix = sprintf('docs/sends/%d/%d', $application->id, $send->id);

            if ($cv !== null && Storage::disk($cv->disk)->exists($cv->path)) {
                $cvPath = $prefix.'/cv.pdf';
                Storage::disk($disk)->put($cvPath, Storage::disk($cv->disk)->get($cv->path) ?? '');
                $send->cv_disk = $disk;
                $send->cv_path = $cvPath;
                $send->cv_size = Storage::disk($disk)->size($cvPath);
            }

            if ($cover !== null && Storage::disk($cover->disk)->exists($cover->path)) {
                $coverPath = $prefix.'/cover.pdf';
                Storage::disk($disk)->put($coverPath, Storage::disk($cover->disk)->get($cover->path) ?? '');
                $send->cover_disk = $disk;
                $send->cover_path = $coverPath;
                $send->cover_size = Storage::disk($disk)->size($coverPath);
            }

            $send->save();

            return $send;
        } catch (Throwable $e) {
            Log::warning('application_doc_send_snapshot_failed', [
                'application_id' => $application->id,
                'apply_attempt_id' => $attempt?->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
