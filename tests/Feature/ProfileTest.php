<?php

namespace Tests\Feature;

use App\Models\CvAsset;
use App\Models\User;
use App\Services\CvStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_put_with_industry_and_no_cv_leaves_completeness_false(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile', ['industry' => 'IT'])
            ->assertOk()
            ->assertJsonPath('industry', ['IT'])
            ->assertJsonPath('complete', false)
            ->assertJsonPath('cv', null);
    }

    public function test_cv_upload_without_named_fields_leaves_completeness_false(): void
    {
        Storage::fake(CvStorage::DISK);
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->post('/api/v1/profile/cv', [
                'cv' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'),
            ])
            ->assertCreated()
            ->assertJsonPath('complete', false)
            ->assertJsonPath('cv.original_name', 'cv.pdf')
            ->assertJsonPath('cv.mime', 'application/pdf');

        $this->assertDatabaseCount('cv_assets', 1);
    }

    public function test_province_prefs_can_be_set_and_cleared(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile', [
                'province' => ['be', 'BY'],
            ])
            ->assertOk()
            ->assertJsonPath('province', ['BE', 'BY']);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile', [
                'province' => ['XX'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile', [
                'province' => [],
            ])
            ->assertOk()
            ->assertJsonPath('province', []);
    }

    public function test_freeform_skill_and_language_levels_are_coerced_not_rejected(): void
    {
        $user = User::factory()->create();

        // AI ingest often stores free-form levels (e.g. "advanced"); saving search prefs
        // re-sends the whole profile and must not 422 on those values.
        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile', [
                'industry' => ['krankenhaus'],
                'language' => 'de',
                'desired_path_types' => ['ausbildung'],
                'province' => ['BE'],
                'skills' => [
                    ['name' => 'HACCP', 'level' => 'advanced'],
                    ['name' => 'Excel', 'level' => 'gut'],
                    ['name' => 'Odd', 'level' => 'wizard'],
                ],
                'languages' => [
                    ['language' => 'Deutsch', 'level' => 'fliessend'],
                    ['language' => 'English', 'level' => 'b2'],
                    ['language' => 'Farsi', 'level' => 'mysterious'],
                ],
                'education_entries' => [
                    [
                        'institution' => 'Test Schule',
                        'status' => 'graduated',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('skills.0.level', 'very_good')
            ->assertJsonPath('skills.1.level', 'good')
            ->assertJsonPath('skills.2.level', null)
            ->assertJsonPath('languages.0.level', 'C1')
            ->assertJsonPath('languages.1.level', 'B2')
            ->assertJsonPath('languages.2.level', null)
            ->assertJsonPath('education_entries.0.status', null)
            ->assertJsonPath('province', ['BE']);
    }

    public function test_structured_fields_without_cv_make_completeness_true(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile', [
                'industry' => 'IT',
                'language' => 'de',
            ])
            ->assertOk()
            ->assertJsonPath('complete', false)
            ->assertJsonMissingPath('city')
            ->assertJsonPath('province', []);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile', [
                'education' => 'Abitur',
                'desired_path' => 'ausbildung',
                'skills' => [
                    ['name' => 'Python', 'level' => 'good'],
                ],
                'languages' => [
                    ['language' => 'Deutsch', 'level' => 'B2'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('complete', true)
            ->assertJsonPath('education', 'Abitur')
            ->assertJsonPath('desired_path', 'ausbildung')
            ->assertJsonPath('desired_path_types', ['ausbildung'])
            ->assertJsonPath('skills.0.name', 'Python')
            ->assertJsonPath('languages.0.language', 'Deutsch')
            ->assertJsonPath('cv', null);
    }

    public function test_pdf_cv_plus_all_four_fields_still_incomplete_without_education_and_path(): void
    {
        Storage::fake(CvStorage::DISK);
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile', [
                'industry' => 'IT',
                'language' => 'de',
            ])
            ->assertOk()
            ->assertJsonPath('complete', false);

        $this->actingAs($user, 'sanctum')
            ->post('/api/v1/profile/cv', [
                'cv' => UploadedFile::fake()->create('resume.pdf', 200, 'application/pdf'),
            ])
            ->assertCreated()
            ->assertJsonPath('complete', false)
            ->assertJsonPath('cv.original_name', 'resume.pdf')
            ->assertJsonPath('cv.mime', 'application/pdf');
    }

    public function test_non_pdf_upload_is_422_and_stores_nothing(): void
    {
        Storage::fake(CvStorage::DISK);
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->post('/api/v1/profile/cv', [
                'cv' => UploadedFile::fake()->create('notes.txt', 20, 'text/plain'),
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        $this->assertDatabaseCount('cv_assets', 0);
        Storage::disk(CvStorage::DISK)->assertDirectoryEmpty('cvs');
    }

    public function test_another_users_profile_by_id_is_404(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();

        $this->actingAs($intruder, 'sanctum')
            ->getJson('/api/v1/profile/'.$owner->id)
            ->assertNotFound();
    }

    public function test_empty_language_on_complete_profile_is_422_and_old_language_remains(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile', [
                'industry' => 'IT',
                'language' => 'de',
                'education' => 'Abitur',
                'desired_path' => 'job',
            ])
            ->assertOk()
            ->assertJsonPath('complete', true);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile', ['language' => ''])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/profile')
            ->assertOk()
            ->assertJsonPath('language', 'de')
            ->assertJsonPath('complete', true);
    }

    public function test_second_pdf_replaces_stored_asset_and_only_one_current_cv_remains(): void
    {
        Storage::fake(CvStorage::DISK);
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->post('/api/v1/profile/cv', [
                'cv' => UploadedFile::fake()->create('first.pdf', 100, 'application/pdf'),
            ])
            ->assertCreated();

        $first = CvAsset::query()->where('user_id', $user->id)->firstOrFail();
        Storage::disk(CvStorage::DISK)->assertExists($first->path);

        $this->actingAs($user, 'sanctum')
            ->post('/api/v1/profile/cv', [
                'cv' => UploadedFile::fake()->create('second.pdf', 150, 'application/pdf'),
            ])
            ->assertCreated()
            ->assertJsonPath('cv.original_name', 'second.pdf');

        $this->assertDatabaseCount('cv_assets', 1);

        $second = CvAsset::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertNotSame($first->path, $second->path);
        Storage::disk(CvStorage::DISK)->assertMissing($first->path);
        Storage::disk(CvStorage::DISK)->assertExists($second->path);
    }

    public function test_staff_can_read_user_profile_fields_without_file_path(): void
    {
        Storage::fake(CvStorage::DISK);
        $user = User::factory()->create();
        $staff = User::factory()->staff()->create();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile', [
                'industry' => 'IT',
                'language' => 'de',
            ])
            ->assertOk();

        $this->actingAs($user, 'sanctum')
            ->post('/api/v1/profile/cv', [
                'cv' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'),
            ])
            ->assertCreated();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile', [
                'education' => 'Abitur',
                'desired_path' => 'ausbildung',
            ])
            ->assertOk();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/users/'.$user->id.'/profile')
            ->assertOk()
            ->assertJsonPath('industry', ['IT'])
            ->assertJsonPath('language', 'de')
            ->assertJsonPath('education', 'Abitur')
            ->assertJsonPath('desired_path', 'ausbildung')
            ->assertJsonPath('complete', true)
            ->assertJsonPath('parse_status', 'unparsed')
            ->assertJsonPath('approval', 'pending')
            ->assertJsonMissingPath('city')
            ->assertJsonPath('province', [])
            ->assertJsonMissingPath('cv')
            ->assertJsonMissingPath('path')
            ->assertJsonMissingPath('disk');
    }

    public function test_admin_can_read_user_profile(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->admin()->create();

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/profile', ['language' => 'de'])
            ->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/users/'.$user->id.'/profile')
            ->assertOk()
            ->assertJsonPath('language', 'de')
            ->assertJsonMissingPath('city')
            ->assertJsonPath('province', [])
            ->assertJsonPath('complete', false);
    }

    public function test_user_cannot_read_another_users_profile_via_staff_route(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();

        $this->actingAs($intruder, 'sanctum')
            ->getJson('/api/v1/users/'.$owner->id.'/profile')
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_staff_can_upload_cv_for_candidate_and_applicant_shows_has_cv(): void
    {
        Storage::fake(CvStorage::DISK);
        $candidate = User::factory()->create();
        $staff = User::factory()->staff()->create();

        $this->actingAs($staff, 'sanctum')
            ->post('/api/v1/users/'.$candidate->id.'/profile/cv', [
                'cv' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'),
            ])
            ->assertCreated()
            ->assertJsonPath('industry', [])
            ->assertJsonPath('language', null)
            ->assertJsonMissingPath('city')
            ->assertJsonPath('province', [])
            ->assertJsonPath('complete', false)
            ->assertJsonPath('parse_status', 'unparsed')
            ->assertJsonPath('approval', 'pending')
            ->assertJsonMissingPath('cv')
            ->assertJsonMissingPath('path')
            ->assertJsonMissingPath('disk');

        $this->assertDatabaseCount('cv_assets', 1);
        $this->assertDatabaseHas('cv_assets', ['user_id' => $candidate->id]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applicants/'.$candidate->id)
            ->assertOk()
            ->assertJsonPath('hasCv', true)
            ->assertJsonPath('profileComplete', false);
    }

    public function test_admin_can_upload_cv_for_candidate(): void
    {
        Storage::fake(CvStorage::DISK);
        $candidate = User::factory()->create();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/users/'.$candidate->id.'/profile/cv', [
                'cv' => UploadedFile::fake()->create('resume.pdf', 120, 'application/pdf'),
            ])
            ->assertCreated()
            ->assertJsonPath('complete', false);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/applicants/'.$candidate->id)
            ->assertOk()
            ->assertJsonPath('hasCv', true);
    }

    public function test_candidate_cannot_upload_cv_via_staff_route(): void
    {
        Storage::fake(CvStorage::DISK);
        $owner = User::factory()->create();
        $intruder = User::factory()->create();

        $this->actingAs($intruder, 'sanctum')
            ->post('/api/v1/users/'.$owner->id.'/profile/cv', [
                'cv' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'),
            ])
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');

        $this->assertDatabaseCount('cv_assets', 0);
    }

    public function test_staff_cannot_upload_cv_for_staff_or_admin_target(): void
    {
        Storage::fake(CvStorage::DISK);
        $staffActor = User::factory()->staff()->create();
        $staffTarget = User::factory()->staff()->create();
        $adminTarget = User::factory()->admin()->create();

        $this->actingAs($staffActor, 'sanctum')
            ->post('/api/v1/users/'.$staffTarget->id.'/profile/cv', [
                'cv' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'),
            ])
            ->assertNotFound()
            ->assertJsonPath('code', 'not_found');

        $this->actingAs($staffActor, 'sanctum')
            ->post('/api/v1/users/'.$adminTarget->id.'/profile/cv', [
                'cv' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'),
            ])
            ->assertNotFound()
            ->assertJsonPath('code', 'not_found');

        $this->assertDatabaseCount('cv_assets', 0);
    }

    public function test_staff_non_pdf_upload_for_candidate_is_422(): void
    {
        Storage::fake(CvStorage::DISK);
        $candidate = User::factory()->create();
        $staff = User::factory()->staff()->create();

        $this->actingAs($staff, 'sanctum')
            ->post('/api/v1/users/'.$candidate->id.'/profile/cv', [
                'cv' => UploadedFile::fake()->create('notes.txt', 20, 'text/plain'),
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        $this->assertDatabaseCount('cv_assets', 0);
    }

    public function test_staff_second_pdf_replaces_candidate_cv_asset(): void
    {
        Storage::fake(CvStorage::DISK);
        $candidate = User::factory()->create();
        $staff = User::factory()->staff()->create();

        $this->actingAs($staff, 'sanctum')
            ->post('/api/v1/users/'.$candidate->id.'/profile/cv', [
                'cv' => UploadedFile::fake()->create('first.pdf', 100, 'application/pdf'),
            ])
            ->assertCreated();

        $first = CvAsset::query()->where('user_id', $candidate->id)->firstOrFail();
        Storage::disk(CvStorage::DISK)->assertExists($first->path);

        $this->actingAs($staff, 'sanctum')
            ->post('/api/v1/users/'.$candidate->id.'/profile/cv', [
                'cv' => UploadedFile::fake()->create('second.pdf', 150, 'application/pdf'),
            ])
            ->assertCreated();

        $this->assertDatabaseCount('cv_assets', 1);

        $second = CvAsset::query()->where('user_id', $candidate->id)->firstOrFail();
        $this->assertNotSame($first->path, $second->path);
        Storage::disk(CvStorage::DISK)->assertMissing($first->path);
        Storage::disk(CvStorage::DISK)->assertExists($second->path);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applicants/'.$candidate->id)
            ->assertOk()
            ->assertJsonPath('hasCv', true);
    }

    public function test_staff_can_update_candidate_profile_fields(): void
    {
        $candidate = User::factory()->create();
        $staff = User::factory()->staff()->create();

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/profile', [
                'industry' => 'IT',
                'language' => 'de',
                'education' => 'Bachelor',
                'desired_path' => 'job',
                'phone' => '+4917612345678',
                'street' => 'Lindenstraße',
                'house_number' => '14',
                'postal_code' => '22529',
                'residence_city' => 'Hamburg',
                'experiences' => [
                    [
                        'title' => 'Werkstudent',
                        'organization' => 'Acme',
                        'current' => true,
                        'description' => 'Support',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('industry', ['IT'])
            ->assertJsonPath('language', 'de')
            ->assertJsonPath('education', 'Bachelor')
            ->assertJsonPath('desired_path', 'job')
            ->assertJsonPath('phone', '+4917612345678')
            ->assertJsonPath('street', 'Lindenstraße')
            ->assertJsonPath('house_number', '14')
            ->assertJsonPath('postal_code', '22529')
            ->assertJsonPath('residence_city', 'Hamburg')
            ->assertJsonPath('experiences.0.title', 'Werkstudent')
            ->assertJsonPath('complete', true)
            ->assertJsonPath('parse_status', 'unparsed')
            ->assertJsonPath('approval', 'pending')
            ->assertJsonMissingPath('city')
            ->assertJsonPath('province', [])
            ->assertJsonMissingPath('cv')
            ->assertJsonMissingPath('path')
            ->assertJsonMissingPath('disk')
            ->assertJsonMissingPath('password');

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/users/'.$candidate->id.'/profile')
            ->assertOk()
            ->assertJsonPath('industry', ['IT'])
            ->assertJsonPath('language', 'de')
            ->assertJsonMissingPath('city')
            ->assertJsonPath('province', []);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applicants/'.$candidate->id)
            ->assertOk()
            ->assertJsonPath('industry', ['IT'])
            ->assertJsonPath('language', 'de')
            ->assertJsonMissingPath('city')
            ->assertJsonPath('province', []);
    }

    public function test_staff_availability_seasons_derive_available_from_and_round_trip(): void
    {
        $candidate = User::factory()->create();
        $staff = User::factory()->staff()->create();

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/profile', [
                'industry' => 'IT',
                'language' => 'de',
                'education' => 'Abitur',
                'desired_path' => 'ausbildung',
                'availability_seasons' => [
                    ['season' => 'spring', 'year' => 2027],
                    ['season' => 'summer', 'year' => 2026],
                    ['season' => 'summer', 'year' => 2026],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('available_from', '2026-06-01')
            ->assertJsonPath('availability_seasons.0.season', 'summer')
            ->assertJsonPath('availability_seasons.0.year', 2026)
            ->assertJsonPath('availability_seasons.1.season', 'spring')
            ->assertJsonPath('availability_seasons.1.year', 2027);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applicants/'.$candidate->id)
            ->assertOk()
            ->assertJsonPath('availableFrom', '2026-06-01')
            ->assertJsonPath('availabilitySeasons.0.season', 'summer')
            ->assertJsonPath('availabilitySeasons.0.year', 2026)
            ->assertJsonPath('availabilitySeasons.1.season', 'spring')
            ->assertJsonPath('availabilitySeasons.1.year', 2027);

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/profile', [
                'availability_seasons' => [],
            ])
            ->assertOk()
            ->assertJsonPath('available_from', null)
            ->assertJsonPath('availability_seasons', []);

        $this->assertDatabaseHas('profiles', [
            'user_id' => $candidate->id,
            'available_from' => null,
        ]);
    }

    public function test_admin_can_update_candidate_profile_fields(): void
    {
        $candidate = User::factory()->create();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/profile', [
                'language' => 'en',
            ])
            ->assertOk()
            ->assertJsonPath('language', 'en')
            ->assertJsonMissingPath('city')
            ->assertJsonMissingPath('password');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/applicants/'.$candidate->id)
            ->assertOk()
            ->assertJsonPath('language', 'en')
            ->assertJsonMissingPath('city');
    }

    public function test_staff_cannot_update_profile_for_staff_or_admin_target(): void
    {
        $staffActor = User::factory()->staff()->create();
        $staffTarget = User::factory()->staff()->create();
        $adminTarget = User::factory()->admin()->create();

        $this->actingAs($staffActor, 'sanctum')
            ->putJson('/api/v1/users/'.$staffTarget->id.'/profile', [
                'language' => 'de',
            ])
            ->assertNotFound()
            ->assertJsonPath('code', 'not_found');

        $this->actingAs($staffActor, 'sanctum')
            ->putJson('/api/v1/users/'.$adminTarget->id.'/profile', [
                'language' => 'de',
            ])
            ->assertNotFound()
            ->assertJsonPath('code', 'not_found');
    }

    public function test_staff_empty_language_on_candidate_profile_is_422_and_old_value_remains(): void
    {
        $candidate = User::factory()->create();
        $staff = User::factory()->staff()->create();

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/profile', [
                'industry' => 'IT',
                'language' => 'de',
            ])
            ->assertOk();

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/profile', ['language' => ''])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/users/'.$candidate->id.'/profile')
            ->assertOk()
            ->assertJsonPath('language', 'de');
    }

    public function test_candidate_cannot_update_profile_via_staff_route(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();

        $this->actingAs($intruder, 'sanctum')
            ->putJson('/api/v1/users/'.$owner->id.'/profile', [
                'language' => 'de',
            ])
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
    }
}
