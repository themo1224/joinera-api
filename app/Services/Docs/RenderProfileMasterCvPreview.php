<?php

namespace App\Services\Docs;

use App\Contracts\PdfRenderer;
use App\Models\User;

/**
 * Staff inline PDF preview of the applicant master CV (stored or ephemeral draft).
 */
class RenderProfileMasterCvPreview
{
    public function __construct(
        private readonly ReadProfileMasterCvText $readMasterCvText,
        private readonly RenderCleanA4SplitHtml $renderHtml,
        private readonly PdfRenderer $pdfRenderer,
    ) {}

    /**
     * @return array{ok: true, bytes: string, filename: string}|array{ok: false, code: string, status: int, message: string}
     */
    public function handle(User $user): array
    {
        $user->loadMissing('profileDocumentAssets');
        $profile = $user->profile ?? $user->ensureProfile();
        $read = $this->readMasterCvText->handle($profile);
        $text = trim($read['text']);

        if ($text === '') {
            return [
                'ok' => false,
                'code' => 'master_cv_missing',
                'status' => 422,
                'message' => 'Master CV text is empty. Add content before previewing.',
            ];
        }

        $html = $this->renderHtml->cvBody($user, $profile, $text);
        $bytes = $this->pdfRenderer->render($html);

        return [
            'ok' => true,
            'bytes' => $bytes,
            'filename' => sprintf('applicant-%d-master-cv.pdf', $user->id),
        ];
    }
}
