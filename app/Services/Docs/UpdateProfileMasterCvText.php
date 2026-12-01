<?php

namespace App\Services\Docs;

use App\Models\Profile;

/**
 * Staff save of the applicant master CV body used by auto-docs prepare.
 */
class UpdateProfileMasterCvText
{
    public const MAX_LENGTH = 50000;

    /**
     * @return array{ok: true, profile: Profile}|array{ok: false, code: string, status: int, message: string}
     */
    public function handle(Profile $profile, string $text): array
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

        if (mb_strlen($trimmed) > self::MAX_LENGTH) {
            return [
                'ok' => false,
                'code' => 'validation_error',
                'status' => 422,
                'message' => 'Master CV text must be at most '.self::MAX_LENGTH.' characters.',
            ];
        }

        $profile->master_cv_body = $trimmed;
        $profile->save();

        return [
            'ok' => true,
            'profile' => $profile,
        ];
    }
}
