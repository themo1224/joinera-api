<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SanitizeProfileFreeTextCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_does_not_write_and_apply_cleans_junk_about(): void
    {
        $user = User::factory()->create();
        $profile = $user->ensureProfile();
        $junk = '(nicht ausgewählt) afghanisch ägyptisch albanisch algerisch andorranisch angolanisch antiguanisch äquatorialguineisch ar: iranisch';
        $profile->about = $junk;
        $profile->save();

        $this->artisan('profiles:sanitize-free-text', [
            '--user' => $user->id,
            '--limit' => 10,
        ])->assertSuccessful();

        $profile->refresh();
        $this->assertSame($junk, $profile->about);

        $this->artisan('profiles:sanitize-free-text', [
            '--user' => $user->id,
            '--apply' => true,
            '--limit' => 10,
        ])->assertSuccessful();

        $profile->refresh();
        $this->assertNull($profile->about);
        $this->assertSame('Staatsangehörigkeit: iranisch', $profile->work_residence_note);
    }

    public function test_command_skips_clean_profiles(): void
    {
        $user = User::factory()->create();
        $profile = $user->ensureProfile();
        $profile->about = 'Zuverlässiger Koch mit Hotel-Erfahrung.';
        $profile->work_residence_note = 'EU Bürger';
        $profile->save();

        $this->artisan('profiles:sanitize-free-text', [
            '--user' => $user->id,
            '--apply' => true,
        ])->assertSuccessful();

        $profile->refresh();
        $this->assertSame('Zuverlässiger Koch mit Hotel-Erfahrung.', $profile->about);
        $this->assertSame('EU Bürger', $profile->work_residence_note);
        $this->assertSame(1, Profile::query()->count());
    }
}
