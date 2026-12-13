<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffProfileAboutSanitizeTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_put_rejects_nationality_option_dump_from_about(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $profile = $candidate->ensureProfile();
        $profile->industry = ['Gastronomie'];
        $profile->language = 'de';
        $profile->about = 'Prior clean about';
        $profile->save();

        $junk = '(nicht ausgewählt) afghanisch ägyptisch albanisch algerisch andorranisch angolanisch antiguanisch äquatorialguineisch ar: iranisch';

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/profile', [
                'about' => $junk,
            ])
            ->assertOk()
            ->assertJsonPath('about', null)
            ->assertJsonPath('work_residence_note', 'Staatsangehörigkeit: iranisch');

        $profile->refresh();
        $this->assertNull($profile->about);
        $this->assertSame('Staatsangehörigkeit: iranisch', $profile->work_residence_note);
    }

    public function test_staff_put_keeps_normal_about_text(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $candidate->ensureProfile();

        $about = 'Zuverlässiger und teamfähiger Koch mit Hotel-Erfahrung.';

        $this->actingAs($staff, 'sanctum')
            ->putJson('/api/v1/users/'.$candidate->id.'/profile', [
                'about' => $about,
            ])
            ->assertOk()
            ->assertJsonPath('about', $about);
    }
}
