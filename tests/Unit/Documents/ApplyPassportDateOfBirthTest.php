<?php

namespace Tests\Unit\Documents;

use App\Enums\Role;
use App\Models\User;
use App\Services\Documents\ApplyPassportDateOfBirth;
use App\Support\Documents\PassportDobExtraction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ApplyPassportDateOfBirthTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_fills_null_dob_from_mrz(): void
    {
        $user = User::factory()->create(['role' => Role::User]);
        $profile = $user->ensureProfile();

        $result = (new ApplyPassportDateOfBirth)->apply(
            $profile,
            new PassportDobExtraction(
                dateOfBirth: '1995-06-15',
                source: PassportDobExtraction::SOURCE_MRZ,
            ),
        );

        $this->assertSame('fill', $result['action']);
        $this->assertSame('1995-06-15', $profile->fresh()->date_of_birth?->format('Y-m-d'));
        $this->assertSame('mrz', $profile->fresh()->date_of_birth_source);
        $this->assertNull($profile->fresh()->date_of_birth_flag);
    }

    #[Test]
    public function it_protects_manual_dob_and_sets_differs_flag(): void
    {
        $user = User::factory()->create(['role' => Role::User]);
        $profile = $user->ensureProfile();
        $profile->date_of_birth = '1990-01-01';
        $profile->date_of_birth_source = PassportDobExtraction::SOURCE_MANUAL;
        $profile->markFieldsEdited(['date_of_birth']);
        $profile->save();

        $result = (new ApplyPassportDateOfBirth)->apply(
            $profile,
            new PassportDobExtraction(
                dateOfBirth: '1995-06-15',
                source: PassportDobExtraction::SOURCE_MRZ,
            ),
        );

        $this->assertSame('protected', $result['action']);
        $this->assertSame('1990-01-01', $profile->fresh()->date_of_birth?->format('Y-m-d'));
        $this->assertSame('manual', $profile->fresh()->date_of_birth_source);
        $this->assertSame('passport_dob_differs', $profile->fresh()->date_of_birth_flag['code'] ?? null);
    }

    #[Test]
    public function it_upgrades_passport_source_to_mrz(): void
    {
        $user = User::factory()->create(['role' => Role::User]);
        $profile = $user->ensureProfile();
        $profile->date_of_birth = '2001-01-01';
        $profile->date_of_birth_source = PassportDobExtraction::SOURCE_PASSPORT;
        $profile->save();

        $result = (new ApplyPassportDateOfBirth)->apply(
            $profile,
            new PassportDobExtraction(
                dateOfBirth: '1974-08-12',
                source: PassportDobExtraction::SOURCE_MRZ,
            ),
        );

        $this->assertSame('upgrade', $result['action']);
        $this->assertSame('1974-08-12', $profile->fresh()->date_of_birth?->format('Y-m-d'));
        $this->assertSame('mrz', $profile->fresh()->date_of_birth_source);
    }

    #[Test]
    public function failed_extract_sets_flag_without_clearing_dob(): void
    {
        $user = User::factory()->create(['role' => Role::User]);
        $profile = $user->ensureProfile();
        $profile->date_of_birth = '1990-01-01';
        $profile->date_of_birth_source = PassportDobExtraction::SOURCE_CV;
        $profile->save();

        $result = (new ApplyPassportDateOfBirth)->apply(
            $profile,
            new PassportDobExtraction(
                flag: [
                    'code' => 'unreadable',
                    'value' => null,
                    'message' => 'Passport date of birth could not be read.',
                    'source' => null,
                ],
            ),
        );

        $this->assertSame('flag', $result['action']);
        $this->assertSame('1990-01-01', $profile->fresh()->date_of_birth?->format('Y-m-d'));
        $this->assertSame('unreadable', $profile->fresh()->date_of_birth_flag['code'] ?? null);
    }

    #[Test]
    public function mark_manual_sets_source_and_clears_flag(): void
    {
        $user = User::factory()->create(['role' => Role::User]);
        $profile = $user->ensureProfile();
        $profile->date_of_birth_flag = ['code' => 'unreadable', 'value' => null, 'message' => 'x', 'source' => null];
        $profile->save();

        (new ApplyPassportDateOfBirth)->markManual($profile, '1989-02-08', save: true);

        $fresh = $profile->fresh();
        $this->assertSame('1989-02-08', $fresh->date_of_birth?->format('Y-m-d'));
        $this->assertSame('manual', $fresh->date_of_birth_source);
        $this->assertNull($fresh->date_of_birth_flag);
    }
}
