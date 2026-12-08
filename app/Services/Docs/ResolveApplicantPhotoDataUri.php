<?php

namespace App\Services\Docs;

use App\Enums\DocumentAssetKind;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * Load the applicant profile photo as a Dompdf-safe data URI (JPEG/PNG).
 */
class ResolveApplicantPhotoDataUri
{
    /** Soft cap so Dompdf HTML stays small (~1.5MB base64 payload). */
    private const MAX_BYTES = 1_500_000;

    public function handle(User $user): ?string
    {
        $asset = $user->relationLoaded('profileDocumentAssets')
            ? $user->profileDocumentAssets->first(
                static function ($row): bool {
                    $kind = $row->kind instanceof DocumentAssetKind
                        ? $row->kind
                        : DocumentAssetKind::tryFrom((string) $row->kind);

                    return $kind === DocumentAssetKind::Photo;
                }
            )
            : $user->profileDocumentAssets()
                ->where('kind', DocumentAssetKind::Photo->value)
                ->first();

        if ($asset === null) {
            return null;
        }

        if (! Storage::disk($asset->disk)->exists($asset->path)) {
            return null;
        }

        $bytes = Storage::disk($asset->disk)->get($asset->path);
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        $mime = strtolower((string) ($asset->mime ?: ''));
        $normalized = $this->normalizeForDompdf($bytes, $mime);
        if ($normalized === null) {
            return null;
        }

        [$outMime, $outBytes] = $normalized;
        if (strlen($outBytes) > self::MAX_BYTES) {
            return null;
        }

        return 'data:'.$outMime.';base64,'.base64_encode($outBytes);
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function normalizeForDompdf(string $bytes, string $mime): ?array
    {
        if ($mime === 'image/jpeg' || $mime === 'image/jpg') {
            return ['image/jpeg', $bytes];
        }
        if ($mime === 'image/png') {
            return ['image/png', $bytes];
        }

        // Dompdf is unreliable with WebP — convert when GD is available.
        if ($mime === 'image/webp' || $this->looksLikeWebp($bytes)) {
            $converted = $this->webpToPng($bytes);
            if ($converted === null) {
                return null;
            }

            return ['image/png', $converted];
        }

        // Fallback: sniff JPEG/PNG magic if mime was missing/wrong.
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return ['image/jpeg', $bytes];
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            return ['image/png', $bytes];
        }

        return null;
    }

    private function looksLikeWebp(string $bytes): bool
    {
        return strlen($bytes) >= 12
            && str_starts_with($bytes, 'RIFF')
            && substr($bytes, 8, 4) === 'WEBP';
    }

    private function webpToPng(string $bytes): ?string
    {
        if (! function_exists('imagecreatefromwebp') || ! function_exists('imagepng')) {
            return null;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'webp');
        if ($tmp === false) {
            return null;
        }

        try {
            file_put_contents($tmp, $bytes);
            $image = @imagecreatefromwebp($tmp);
            if ($image === false) {
                return null;
            }

            try {
                ob_start();
                imagepng($image);
                $png = ob_get_clean();

                return is_string($png) && $png !== '' ? $png : null;
            } finally {
                imagedestroy($image);
            }
        } finally {
            @unlink($tmp);
        }
    }
}
