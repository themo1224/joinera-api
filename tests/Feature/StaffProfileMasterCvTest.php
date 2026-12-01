<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Docs\UpdateProfileMasterCvText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffProfileMasterCvTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_get_returns_profile_draft_when_master_empty(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $profile = $candidate->ensureProfile();
        $profile->fill([
            'about' => 'Ich bin zuverlässig und lernbereit.',
            'experiences' => [
                [
                    'organization' => 'Beispiel GmbH',
                    'title' => 'Praktikant',
                    'start' => '2024-01',
                    'end' => '2024-06',
                    'description' => 'Support und Dokumentation.',
                ],
            ],
        ]);
        $profile->save();

        $response = $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/users/'.$candidate->id.'/profile/cv/text')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('source', 'profile')
            ->assertJsonPath('hasStored', false);

        $text = (string) $response->json('text');
        $this->assertStringContainsString('Über mich', $text);
        $this->assertStringContainsString('Ich bin zuverlässig und lernbereit.', $text);
        $this->assertStringContainsString('Berufserfahrung', $text);
    }

    public function test_staff_put_persists_master_and_get_returns_stored(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $candidate->ensureProfile();

        $body = "Über mich\nStarker Teamplayer.\n\nBerufserfahrung\nFirma — Rolle";

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/profile/cv/text', ['text' => $body])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('userId', $candidate->id);

        $this->assertSame($body, $candidate->fresh()->profile?->master_cv_body);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/users/'.$candidate->id.'/profile/cv/text')
            ->assertOk()
            ->assertJsonPath('source', 'stored')
            ->assertJsonPath('hasStored', true)
            ->assertJsonPath('text', $body);
    }

    public function test_admin_can_update_master_cv(): void
    {
        $admin = User::factory()->admin()->create();
        $candidate = User::factory()->create();
        $candidate->ensureProfile();

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/profile/cv/text', [
                'text' => 'Master Lebenslauf Text',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_candidate_cannot_access_master_cv_endpoints(): void
    {
        $candidate = User::factory()->create();
        $candidate->ensureProfile();

        $this->actingAs($candidate, 'sanctum')
            ->getJson('/api/v1/users/'.$candidate->id.'/profile/cv/text')
            ->assertForbidden();

        $this->actingAs($candidate, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/profile/cv/text', [
                'text' => 'Should not save',
            ])
            ->assertForbidden();
    }

    public function test_guest_cannot_access_master_cv_endpoints(): void
    {
        $candidate = User::factory()->create();
        $candidate->ensureProfile();

        $this->getJson('/api/v1/users/'.$candidate->id.'/profile/cv/text')
            ->assertUnauthorized();

        $this->putJson('/api/v1/users/'.$candidate->id.'/profile/cv/text', [
            'text' => 'Nope',
        ])->assertUnauthorized();
    }

    public function test_non_user_target_returns_not_found(): void
    {
        $staff = User::factory()->staff()->create();
        $otherStaff = User::factory()->staff()->create();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/users/'.$otherStaff->id.'/profile/cv/text')
            ->assertNotFound()
            ->assertJsonPath('code', 'not_found');
    }

    public function test_put_rejects_empty_and_oversized_text(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $candidate->ensureProfile();

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/profile/cv/text', ['text' => '   '])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error');

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/profile/cv/text', [
                'text' => str_repeat('a', UpdateProfileMasterCvText::MAX_LENGTH + 1),
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_error');
    }

    public function test_staff_profile_show_includes_has_master_cv_flag_not_body(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $profile = $candidate->ensureProfile();
        $profile->master_cv_body = 'Gespeicherter Master';
        $profile->save();

        $response = $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/users/'.$candidate->id.'/profile')
            ->assertOk()
            ->assertJsonPath('has_master_cv', true);

        $this->assertArrayNotHasKey('master_cv_body', $response->json());
    }

    public function test_staff_preview_returns_inline_pdf_for_stored_master(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create(['name' => 'Ada Example']);
        $profile = $candidate->ensureProfile();
        $profile->master_cv_body = "Über mich\nStarker Teamplayer.";
        $profile->save();

        $response = $this->actingAs($staff, 'sanctum')
            ->get('/api/v1/users/'.$candidate->id.'/profile/cv/preview')
            ->assertOk();

        $this->assertStringContainsString('application/pdf', (string) $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->streamedContent());
    }

    public function test_staff_preview_uses_profile_draft_when_master_not_stored(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $profile = $candidate->ensureProfile();
        $profile->about = 'Draft about for preview.';
        $profile->save();

        $response = $this->actingAs($staff, 'sanctum')
            ->get('/api/v1/users/'.$candidate->id.'/profile/cv/preview')
            ->assertOk();

        $this->assertStringStartsWith('%PDF', $response->streamedContent());
    }

    public function test_staff_preview_rejects_empty_master(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $candidate->ensureProfile();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/users/'.$candidate->id.'/profile/cv/preview')
            ->assertStatus(422)
            ->assertJsonPath('code', 'master_cv_missing');
    }

    public function test_candidate_cannot_preview_master_cv(): void
    {
        $candidate = User::factory()->create();
        $profile = $candidate->ensureProfile();
        $profile->master_cv_body = 'Secret master';
        $profile->save();

        $this->actingAs($candidate, 'sanctum')
            ->getJson('/api/v1/users/'.$candidate->id.'/profile/cv/preview')
            ->assertForbidden();
    }
}
