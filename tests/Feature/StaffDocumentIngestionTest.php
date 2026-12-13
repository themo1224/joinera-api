<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use App\Services\CvStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StaffDocumentIngestionTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_parse_uploaded_cv_with_fixture_parser(): void
    {
        Storage::fake(CvStorage::DISK);
        $staff = User::factory()->create(['role' => Role::Staff]);
        $candidate = User::factory()->create(['role' => Role::User, 'name' => 'Test Candidate']);

        $this->actingAs($staff, 'sanctum')
            ->post("/api/v1/users/{$candidate->id}/profile/cv", [
                'cv' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'),
            ])
            ->assertCreated();

        $this->actingAs($staff, 'sanctum')
            ->postJson("/api/v1/users/{$candidate->id}/profile/parse")
            ->assertOk()
            ->assertJsonPath('industry', ['IT'])
            ->assertJsonPath('language', 'de')
            ->assertJsonPath('parse_status', 'parsed');
    }

    public function test_staff_can_upload_passport_document_slot(): void
    {
        Storage::fake(CvStorage::DISK);
        Storage::fake('local');
        $staff = User::factory()->create(['role' => Role::Staff]);
        $candidate = User::factory()->create(['role' => Role::User, 'name' => 'Chaimae Modden Malki']);

        $response = $this->actingAs($staff, 'sanctum')
            ->post("/api/v1/users/{$candidate->id}/profile/documents", [
                'kind' => 'passport',
                'document' => UploadedFile::fake()->create('passport.pdf', 100, 'application/pdf'),
            ]);

        $response->assertCreated()
            ->assertJsonPath('uploaded_document.kind', 'passport');

        $this->assertDatabaseHas('profile_document_assets', [
            'user_id' => $candidate->id,
            'kind' => 'passport',
        ]);
    }

    public function test_staff_can_patch_date_of_birth(): void
    {
        $staff = User::factory()->create(['role' => Role::Staff]);
        $candidate = User::factory()->create(['role' => Role::User]);
        $candidate->ensureProfile();

        $this->actingAs($staff, 'sanctum')
            ->putJson("/api/v1/users/{$candidate->id}/profile", [
                'date_of_birth' => '1989-02-08',
                'industry' => ['IT'],
                'language' => 'de',
                'desired_path' => 'job',
            ])
            ->assertOk()
            ->assertJsonPath('date_of_birth', '1989-02-08')
            ->assertJsonPath('date_of_birth_source', 'manual');

        $this->assertSame('manual', $candidate->fresh()->profile?->date_of_birth_source);
    }

    public function test_staff_cannot_patch_future_date_of_birth(): void
    {
        $staff = User::factory()->create(['role' => Role::Staff]);
        $candidate = User::factory()->create(['role' => Role::User]);
        $candidate->ensureProfile();

        $this->actingAs($staff, 'sanctum')
            ->putJson("/api/v1/users/{$candidate->id}/profile", [
                'date_of_birth' => now()->toDateString(),
                'industry' => ['IT'],
                'language' => 'de',
                'desired_path' => 'job',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date_of_birth']);
    }

    public function test_analyze_documents_requires_all_four_slots(): void
    {
        $staff = User::factory()->create(['role' => Role::Staff]);
        $candidate = User::factory()->create(['role' => Role::User, 'name' => 'Incomplete Docs']);

        $this->actingAs($staff, 'sanctum')
            ->postJson("/api/v1/users/{$candidate->id}/profile/analyze-documents")
            ->assertStatus(422)
            ->assertJsonPath('code', 'documents_incomplete');
    }

    public function test_staff_can_upload_about_4mb_passport_pdf(): void
    {
        Storage::fake(CvStorage::DISK);
        Storage::fake('local');
        $staff = User::factory()->create(['role' => Role::Staff]);
        $candidate = User::factory()->create(['role' => Role::User, 'name' => 'Size Ok Candidate']);

        // UploadedFile::fake()->create size is kilobytes — ~4 MB under max:25600.
        $this->actingAs($staff, 'sanctum')
            ->post("/api/v1/users/{$candidate->id}/profile/documents", [
                'kind' => 'passport',
                'document' => UploadedFile::fake()->create('passport.pdf', 4096, 'application/pdf'),
            ])
            ->assertCreated()
            ->assertJsonPath('uploaded_document.kind', 'passport');
    }

    public function test_staff_cv_over_25mb_is_rejected(): void
    {
        Storage::fake(CvStorage::DISK);
        $staff = User::factory()->create(['role' => Role::Staff]);
        $candidate = User::factory()->create(['role' => Role::User]);

        $this->actingAs($staff, 'sanctum')
            ->post("/api/v1/users/{$candidate->id}/profile/cv", [
                'cv' => UploadedFile::fake()->create('huge.pdf', 25601, 'application/pdf'),
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');
    }

    public function test_staff_can_upload_photo_slot_without_parsing(): void
    {
        Storage::fake('local');
        $staff = User::factory()->create(['role' => Role::Staff]);
        $candidate = User::factory()->create(['role' => Role::User, 'name' => 'Photo Candidate']);

        $response = $this->actingAs($staff, 'sanctum')
            ->post("/api/v1/users/{$candidate->id}/profile/documents", [
                'kind' => 'photo',
                'document' => UploadedFile::fake()->image('headshot.jpg', 200, 200),
            ]);

        $response->assertCreated()
            ->assertJsonPath('uploaded_document.kind', 'photo')
            ->assertJsonPath('ingestion', null)
            ->assertJsonPath('parse_error', null);

        $this->assertDatabaseHas('profile_document_assets', [
            'user_id' => $candidate->id,
            'kind' => 'photo',
        ]);
    }

    public function test_staff_photo_rejects_pdf(): void
    {
        Storage::fake('local');
        $staff = User::factory()->create(['role' => Role::Staff]);
        $candidate = User::factory()->create(['role' => Role::User]);

        $this->actingAs($staff, 'sanctum')
            ->post("/api/v1/users/{$candidate->id}/profile/documents", [
                'kind' => 'photo',
                'document' => UploadedFile::fake()->create('photo.pdf', 100, 'application/pdf'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['document']);
    }

    public function test_staff_can_download_uploaded_photo(): void
    {
        Storage::fake('local');
        $staff = User::factory()->create(['role' => Role::Staff]);
        $candidate = User::factory()->create(['role' => Role::User, 'name' => 'Photo Candidate']);

        $this->actingAs($staff, 'sanctum')
            ->post("/api/v1/users/{$candidate->id}/profile/documents", [
                'kind' => 'photo',
                'document' => UploadedFile::fake()->image('headshot.jpg', 200, 200),
            ])
            ->assertCreated();

        $this->actingAs($staff, 'sanctum')
            ->get("/api/v1/users/{$candidate->id}/profile/documents/photo")
            ->assertOk()
            ->assertHeader('content-type', 'image/jpeg');
    }

    public function test_staff_photo_download_404_when_missing(): void
    {
        Storage::fake('local');
        $staff = User::factory()->create(['role' => Role::Staff]);
        $candidate = User::factory()->create(['role' => Role::User]);

        $this->actingAs($staff, 'sanctum')
            ->get("/api/v1/users/{$candidate->id}/profile/documents/photo")
            ->assertNotFound()
            ->assertJsonPath('code', 'not_found');
    }

    public function test_staff_photo_download_404_for_non_photo_kind(): void
    {
        Storage::fake('local');
        $staff = User::factory()->create(['role' => Role::Staff]);
        $candidate = User::factory()->create(['role' => Role::User]);

        $this->actingAs($staff, 'sanctum')
            ->post("/api/v1/users/{$candidate->id}/profile/documents", [
                'kind' => 'passport',
                'document' => UploadedFile::fake()->create('passport.pdf', 100, 'application/pdf'),
            ])
            ->assertCreated();

        $this->actingAs($staff, 'sanctum')
            ->get("/api/v1/users/{$candidate->id}/profile/documents/passport")
            ->assertNotFound()
            ->assertJsonPath('code', 'not_found');
    }

    public function test_staff_photo_download_404_for_staff_user(): void
    {
        Storage::fake('local');
        $staff = User::factory()->create(['role' => Role::Staff]);
        $otherStaff = User::factory()->create(['role' => Role::Staff]);

        $this->actingAs($staff, 'sanctum')
            ->get("/api/v1/users/{$otherStaff->id}/profile/documents/photo")
            ->assertNotFound()
            ->assertJsonPath('code', 'not_found');
    }
}
