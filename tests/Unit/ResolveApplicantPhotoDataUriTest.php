<?php

namespace Tests\Unit;

use App\Enums\DocumentAssetKind;
use App\Models\ProfileDocumentAsset;
use App\Models\User;
use App\Services\Docs\ResolveApplicantPhotoDataUri;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ResolveApplicantPhotoDataUriTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_null_when_user_has_no_photo(): void
    {
        $user = User::factory()->create();

        $this->assertNull((new ResolveApplicantPhotoDataUri)->handle($user));
    }

    public function test_embeds_small_jpeg_as_data_uri(): void
    {
        $user = User::factory()->create();
        $this->storePhoto($user, $this->makeJpeg(80, 80), 'image/jpeg');

        $uri = (new ResolveApplicantPhotoDataUri)->handle($user->fresh());

        $this->assertIsString($uri);
        $this->assertStringStartsWith('data:image/jpeg;base64,', $uri);
    }

    public function test_downscales_large_jpeg_instead_of_dropping(): void
    {
        $this->assertTrue(function_exists('imagecreatetruecolor'), 'GD required for photo resize');

        $user = User::factory()->create();
        // Larger than the Dompdf embed soft-cap so resize must run (not drop).
        $large = $this->makeJpeg(2400, 1800, quality: 95);
        $this->assertGreaterThan(200_000, strlen($large));
        $this->storePhoto($user, $large, 'image/jpeg');

        $uri = (new ResolveApplicantPhotoDataUri)->handle($user->fresh());

        $this->assertIsString($uri);
        $this->assertStringStartsWith('data:image/jpeg;base64,', $uri);
        $payload = base64_decode(substr($uri, strlen('data:image/jpeg;base64,')), true);
        $this->assertIsString($payload);
        $this->assertLessThan(strlen($large), strlen($payload));
        $this->assertLessThanOrEqual(200_000, strlen($payload));

        // Non-square uploads are center-cropped to a square for circular CV/cover avatars.
        $decoded = @imagecreatefromstring($payload);
        $this->assertNotFalse($decoded);
        $this->assertSame(imagesx($decoded), imagesy($decoded));
        $this->assertLessThanOrEqual(320, imagesx($decoded));
        imagedestroy($decoded);
    }

    public function test_converts_png_with_alpha_to_dompdf_safe_data_uri(): void
    {
        $this->assertTrue(function_exists('imagecreatetruecolor'), 'GD required');
        $this->assertTrue(
            function_exists('imagejpeg') || function_exists('imagepng'),
            'GD JPEG or PNG encode required'
        );

        $user = User::factory()->create();
        $this->storePhoto($user, $this->makePng(120, 120), 'image/png');

        $uri = (new ResolveApplicantPhotoDataUri)->handle($user->fresh());

        $this->assertIsString($uri);
        $this->assertMatchesRegularExpression('#^data:image/(jpeg|png);base64,#', $uri);
    }

    public function test_large_png_is_resized_even_without_jpeg_encode(): void
    {
        $this->assertTrue(function_exists('imagecreatetruecolor') && function_exists('imagepng'));

        $user = User::factory()->create();
        $large = $this->makeNoisyPng(900, 1200);
        $this->assertGreaterThan(200_000, strlen($large));
        $this->storePhoto($user, $large, 'image/png');

        $uri = (new ResolveApplicantPhotoDataUri)->handle($user->fresh());

        $this->assertIsString($uri);
        $this->assertMatchesRegularExpression('#^data:image/(jpeg|png);base64,#', $uri);
        $prefix = str_starts_with($uri, 'data:image/jpeg;base64,')
            ? 'data:image/jpeg;base64,'
            : 'data:image/png;base64,';
        $payload = base64_decode(substr($uri, strlen($prefix)), true);
        $this->assertIsString($payload);
        $this->assertLessThanOrEqual(200_000, strlen($payload));
        $decoded = @imagecreatefromstring($payload);
        $this->assertNotFalse($decoded);
        $this->assertSame(imagesx($decoded), imagesy($decoded));
        $this->assertLessThanOrEqual(320, imagesx($decoded));
        imagedestroy($decoded);
    }

    private function storePhoto(User $user, string $bytes, string $mime): void
    {
        Storage::fake('local');
        $path = 'profile-docs/'.$user->id.'/photo/test.jpg';
        Storage::disk('local')->put($path, $bytes);

        ProfileDocumentAsset::query()->create([
            'user_id' => $user->id,
            'kind' => DocumentAssetKind::Photo,
            'disk' => 'local',
            'path' => $path,
            'original_name' => 'avatar.jpg',
            'mime' => $mime,
            'size' => strlen($bytes),
        ]);
    }

    private function makeJpeg(int $width, int $height, int $quality = 90): string
    {
        $image = imagecreatetruecolor($width, $height);
        $this->assertNotFalse($image);
        // Non-flat noise so JPEG does not collapse to a tiny file.
        for ($y = 0; $y < $height; $y += 8) {
            for ($x = 0; $x < $width; $x += 8) {
                $color = imagecolorallocate($image, ($x * 3) % 255, ($y * 5) % 255, ($x + $y) % 255);
                imagefilledrectangle($image, $x, $y, $x + 7, $y + 7, $color);
            }
        }
        ob_start();
        imagejpeg($image, null, $quality);
        $bytes = ob_get_clean();
        imagedestroy($image);
        $this->assertIsString($bytes);

        return $bytes;
    }

    private function makePng(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        $this->assertNotFalse($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
        imagefilledrectangle($image, 0, 0, $width, $height, $transparent);
        $red = imagecolorallocatealpha($image, 200, 40, 40, 0);
        imagefilledellipse($image, (int) ($width / 2), (int) ($height / 2), 60, 60, $red);
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        imagedestroy($image);
        $this->assertIsString($bytes);

        return $bytes;
    }

    private function makeNoisyPng(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        $this->assertNotFalse($image);
        for ($y = 0; $y < $height; $y += 4) {
            for ($x = 0; $x < $width; $x += 4) {
                $color = imagecolorallocate($image, ($x * 3) % 255, ($y * 5) % 255, ($x + $y) % 255);
                imagefilledrectangle($image, $x, $y, $x + 3, $y + 3, $color);
            }
        }
        ob_start();
        imagepng($image, null, 0);
        $bytes = ob_get_clean();
        imagedestroy($image);
        $this->assertIsString($bytes);

        return $bytes;
    }
}
