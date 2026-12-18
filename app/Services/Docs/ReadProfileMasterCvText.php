<?php

namespace App\Services\Docs;

use App\Models\Profile;
use App\Support\CvBodyFormAnswerStrip;

/**
 * Staff read of the applicant master CV body (stored or ephemeral profile draft).
 */
class ReadProfileMasterCvText
{
    public function __construct(
        private readonly BuildCvBodyDraftFromProfile $cvBodyDraft,
    ) {}

    /**
     * @return array{text: string, source: 'stored'|'profile'|'empty', hasStored: bool}
     */
    public function handle(Profile $profile): array
    {
        $stored = trim((string) ($profile->master_cv_body ?? ''));
        if ($stored !== '') {
            return [
                // Strip Über mich form-answer junk from already-polluted masters for prepare/preview.
                'text' => CvBodyFormAnswerStrip::stripUeberMichLabeledLines($stored),
                'source' => 'stored',
                'hasStored' => true,
            ];
        }

        $draft = $this->cvBodyDraft->handle($profile);
        if ($draft !== '') {
            return [
                'text' => $draft,
                'source' => 'profile',
                'hasStored' => false,
            ];
        }

        return [
            'text' => '',
            'source' => 'empty',
            'hasStored' => false,
        ];
    }
}
