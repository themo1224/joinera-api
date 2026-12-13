<?php

namespace Tests\Feature;

use App\Enums\DocumentAssetKind;
use App\Enums\Role;
use App\Models\ProfileDocumentAsset;
use App\Models\User;
use App\Services\Documents\ExtractPassportDateOfBirth;
use App\Support\Documents\PassportDobExtraction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class BackfillPassportDateOfBirthCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_does_not_write(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['role' => Role::User, 'name' => 'Backfill Candidate']);
        $profile = $user->ensureProfile();
        $this->attachPassport($user);

        $extractor = Mockery::mock(ExtractPassportDateOfBirth::class);
        $extractor->shouldReceive('fromUserPassport')
            ->once()
            ->andReturn(new PassportDobExtraction(
                dateOfBirth: '1974-08-12',
                source: PassportDobExtraction::SOURCE_MRZ,
            ));
        $this->app->instance(ExtractPassportDateOfBirth::class, $extractor);

        $this->artisan('profiles:backfill-passport-dob', [
            '--dry-run' => true,
            '--user' => $user->id,
            '--limit' => 10,
        ])->assertSuccessful();

        $this->assertNull($profile->fresh()->date_of_birth);
    }

    public function test_apply_fills_null_dob_and_second_run_skips(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['role' => Role::User, 'name' => 'Backfill Apply']);
        $profile = $user->ensureProfile();
        $this->attachPassport($user);

        $extraction = new PassportDobExtraction(
            dateOfBirth: '1974-08-12',
            source: PassportDobExtraction::SOURCE_MRZ,
        );
        $extractor = Mockery::mock(ExtractPassportDateOfBirth::class);
        $extractor->shouldReceive('fromUserPassport')
            ->once()
            ->andReturn($extraction);
        $this->app->instance(ExtractPassportDateOfBirth::class, $extractor);

        $this->artisan('profiles:backfill-passport-dob', [
            '--apply' => true,
            '--user' => $user->id,
            '--limit' => 10,
        ])->assertSuccessful();

        $fresh = $profile->fresh();
        $this->assertSame('1974-08-12', $fresh->date_of_birth?->format('Y-m-d'));
        $this->assertSame(PassportDobExtraction::SOURCE_MRZ, $fresh->date_of_birth_source);

        // --only-null default: already-filled profile is out of selection (idempotent no-op).
        $this->artisan('profiles:backfill-passport-dob', [
            '--apply' => true,
            '--user' => $user->id,
            '--limit' => 10,
        ])->assertSuccessful();

        $this->assertSame('1974-08-12', $profile->fresh()->date_of_birth?->format('Y-m-d'));
        $this->assertSame(PassportDobExtraction::SOURCE_MRZ, $profile->fresh()->date_of_birth_source);
    }

    private function attachPassport(User $user): void
    {
        $path = "docs/{$user->id}/passport.pdf";
        Storage::disk('local')->put($path, '%PDF-1.4 passport');
        ProfileDocumentAsset::query()->create([
            'user_id' => $user->id,
            'kind' => DocumentAssetKind::Passport,
            'disk' => 'local',
            'path' => $path,
            'original_name' => 'passport.pdf',
            'mime' => 'application/pdf',
            'size' => 20,
        ]);
    }
}
