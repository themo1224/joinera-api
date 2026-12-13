<?php

namespace App\Services\Docs;

use App\Enums\DocumentAssetKind;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Load the applicant profile photo as a Dompdf-safe data URI (JPEG/PNG).
 *
 * Uploads allow up to 5MB; Dompdf embeds blow up with large base64 payloads, so
 * oversized photos are downscaled/recompressed instead of being dropped (which
 * previously left CVs with initials only).
 */
class ResolveApplicantPhotoDataUri
{
    /** Soft cap after normalize (~200KB keeps Dompdf HTML lean). */
    private const MAX_BYTES = 200_000;

    /** Longest edge for CV avatar embed. */
    private const MAX_EDGE = 320;

    public function handle(User $user): ?string
    {
        $asset = $this->findPhotoAsset($user);
        if ($asset === null) {
            return null;
        }

        if (! Storage::disk($asset->disk)->exists($asset->path)) {
            Log::warning('docs.photo_missing_on_disk', [
                'user_id' => $user->id,
                'disk' => $asset->disk,
                'path' => $asset->path,
            ]);

            return null;
        }

        $bytes = Storage::disk($asset->disk)->get($asset->path);
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        $mime = strtolower((string) ($asset->mime ?: ''));
        $normalized = $this->normalizeForDompdf($bytes, $mime);
        if ($normalized === null) {
            Log::warning('docs.photo_normalize_failed', [
                'user_id' => $user->id,
                'mime' => $mime,
                'bytes' => strlen($bytes),
            ]);

            return null;
        }

        [$outMime, $outBytes] = $normalized;
        if (strlen($outBytes) > self::MAX_BYTES) {
            Log::warning('docs.photo_still_too_large', [
                'user_id' => $user->id,
                'bytes' => strlen($outBytes),
            ]);

            return null;
        }

        return 'data:'.$outMime.';base64,'.base64_encode($outBytes);
    }

    private function findPhotoAsset(User $user): mixed
    {
        if ($user->relationLoaded('profileDocumentAssets')) {
            return $user->profileDocumentAssets->first(
                static function ($row): bool {
                    $kind = $row->kind instanceof DocumentAssetKind
                        ? $row->kind
                        : DocumentAssetKind::tryFrom((string) $row->kind);

                    return $kind === DocumentAssetKind::Photo;
                }
            );
        }

        // Plain unit fixtures use `new User([...])` without a DB connection.
        if (! $user->exists) {
            return null;
        }

        return $user->profileDocumentAssets()
            ->where('kind', DocumentAssetKind::Photo->value)
            ->first();
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function normalizeForDompdf(string $bytes, string $mime): ?array
    {
        // Prefer GD resize path whenever available — handles large JPEG/PNG/WebP.
        // Some PHP GD builds ship without JPEG encode (imagejpeg missing); PNG fallback covers that.
        $resized = $this->resizeForDompdf($bytes, $mime);
        if ($resized !== null) {
            return $resized;
        }

        if ($mime === 'image/jpeg' || $mime === 'image/jpg') {
            return strlen($bytes) <= self::MAX_BYTES ? ['image/jpeg', $bytes] : null;
        }
        if ($mime === 'image/png') {
            return strlen($bytes) <= self::MAX_BYTES ? ['image/png', $bytes] : null;
        }

        // Dompdf is unreliable with WebP — convert when GD is available (already tried above).
        if ($mime === 'image/webp' || $this->looksLikeWebp($bytes)) {
            return null;
        }

        // Fallback: sniff JPEG/PNG magic if mime was missing/wrong.
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return strlen($bytes) <= self::MAX_BYTES ? ['image/jpeg', $bytes] : null;
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            return strlen($bytes) <= self::MAX_BYTES ? ['image/png', $bytes] : null;
        }

        return null;
    }

    /**
     * Center-crop + downscale for circular CV/cover avatars.
     *
     * @return array{0: string, 1: string}|null [mime, bytes]
     */
    private function resizeForDompdf(string $bytes, string $mime): ?array
    {
        $canJpeg = function_exists('imagejpeg');
        $canPng = function_exists('imagepng');
        if (! function_exists('imagecreatetruecolor') || (! $canJpeg && ! $canPng)) {
            return null;
        }

        $image = $this->createImageFromBytes($bytes, $mime);
        if ($image === null) {
            return null;
        }

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            if ($width < 1 || $height < 1) {
                return null;
            }

            // Center-crop to square so circular CV/cover avatars frame the face correctly.
            $side = min($width, $height);
            $srcX = (int) max(0, (int) floor(($width - $side) / 2));
            $srcY = (int) max(0, (int) floor(($height - $side) / 2));
            $target = max(1, min(self::MAX_EDGE, $side));

            if ($target !== $width || $target !== $height || $srcX !== 0 || $srcY !== 0) {
                $canvas = imagecreatetruecolor($target, $target);
                if ($canvas === false) {
                    return null;
                }

                // White background so PNG/WebP alpha does not go black when flattening.
                $white = imagecolorallocate($canvas, 255, 255, 255);
                if ($white !== false) {
                    imagefilledrectangle($canvas, 0, 0, $target, $target, $white);
                }
                imagecopyresampled($canvas, $image, 0, 0, $srcX, $srcY, $target, $target, $side, $side);
                imagedestroy($image);
                $image = $canvas;
            }

            if ($canJpeg) {
                foreach ([85, 75, 65, 55] as $quality) {
                    ob_start();
                    imagejpeg($image, null, $quality);
                    $jpeg = ob_get_clean();
                    if (! is_string($jpeg) || $jpeg === '') {
                        continue;
                    }
                    if (strlen($jpeg) <= self::MAX_BYTES) {
                        return ['image/jpeg', $jpeg];
                    }
                }
            }

            if ($canPng) {
                foreach ([6, 7, 8, 9] as $compression) {
                    ob_start();
                    imagepng($image, null, $compression);
                    $png = ob_get_clean();
                    if (! is_string($png) || $png === '') {
                        continue;
                    }
                    if (strlen($png) <= self::MAX_BYTES) {
                        return ['image/png', $png];
                    }
                }
            }

            return null;
        } finally {
            imagedestroy($image);
        }
    }

    /**
     * @return \GdImage|null
     */
    private function createImageFromBytes(string $bytes, string $mime): mixed
    {
        if ($mime === 'image/webp' || $this->looksLikeWebp($bytes)) {
            if (function_exists('imagecreatefromwebp')) {
                $fromWebp = $this->imageFromTempFile($bytes, 'webp', static function (string $path) {
                    return @imagecreatefromwebp($path);
                });
                if ($fromWebp !== null) {
                    return $fromWebp;
                }
            }
        } elseif ($mime === 'image/png' || str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            if (function_exists('imagecreatefrompng')) {
                $fromPng = $this->imageFromTempFile($bytes, 'png', static function (string $path) {
                    return @imagecreatefrompng($path);
                });
                if ($fromPng !== null) {
                    return $fromPng;
                }
            }
        } elseif (
            $mime === 'image/jpeg'
            || $mime === 'image/jpg'
            || str_starts_with($bytes, "\xFF\xD8\xFF")
            || $mime === ''
            || $mime === 'application/octet-stream'
        ) {
            if (function_exists('imagecreatefromjpeg')) {
                $fromJpeg = $this->imageFromTempFile($bytes, 'jpg', static function (string $path) {
                    return @imagecreatefromjpeg($path);
                });
                if ($fromJpeg !== null) {
                    return $fromJpeg;
                }
            }
        }

        // Last resort: let GD sniff (also covers failed typed loaders above).
        if (function_exists('imagecreatefromstring')) {
            $image = @imagecreatefromstring($bytes);

            return $image === false ? null : $image;
        }

        return null;
    }

    /**
     * @param  callable(string):(\GdImage|false)  $loader
     * @return \GdImage|null
     */
    private function imageFromTempFile(string $bytes, string $extension, callable $loader): mixed
    {
        $tmp = tempnam(sys_get_temp_dir(), 'cvphoto');
        if ($tmp === false) {
            return null;
        }

        // Some GD builds are picky about extensionless temp paths.
        $path = $tmp.'.'.$extension;
        @unlink($tmp);

        try {
            if (file_put_contents($path, $bytes) === false) {
                return null;
            }
            $image = $loader($path);

            return $image === false ? null : $image;
        } finally {
            @unlink($path);
        }
    }

    private function looksLikeWebp(string $bytes): bool
    {
        return strlen($bytes) >= 12
            && str_starts_with($bytes, 'RIFF')
            && substr($bytes, 8, 4) === 'WEBP';
    }
}
