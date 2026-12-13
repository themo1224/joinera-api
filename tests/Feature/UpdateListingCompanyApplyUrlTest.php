<?php

namespace Tests\Feature;

use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Enums\Role;
use App\Models\CandidateListingMatch;
use App\Models\Listing;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UpdateListingCompanyApplyUrlTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_can_set_company_apply_url_and_reopen_skips(): void
    {
        $staff = User::factory()->create(['role' => Role::Staff]);
        Sanctum::actingAs($staff);

        $candidate = User::factory()->create(['role' => Role::User]);
        $listing = Listing::factory()->create([
            'source' => 'azubiyo',
            'apply_url' => null,
            'url' => 'https://www.azubiyo.de/stellen/1',
        ]);
        $match = CandidateListingMatch::factory()->create([
            'user_id' => $candidate->id,
            'listing_id' => $listing->id,
            'status' => MatchStatus::Skipped,
            'hard_skip_reason' => MatchHardSkipReason::MissingCompanyApplyUrl,
        ]);

        $response = $this->putJson("/api/v1/listings/{$listing->id}/apply-url", [
            'applyUrl' => 'https://karriere.firma.example.test/jobs/1/bewerben',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('rematched', 1);

        $listing->refresh();
        $match->refresh();
        $this->assertSame('https://karriere.firma.example.test/jobs/1/bewerben', $listing->apply_url);
        $this->assertNotNull($listing->apply_url_fixed_at);
        $this->assertSame('ready', $response->json('listing.applyLinkStatus'));
        $this->assertSame(MatchStatus::Proposed, $match->status);
        $this->assertNull($match->hard_skip_reason);
    }

    public function test_board_url_is_rejected(): void
    {
        $staff = User::factory()->create(['role' => Role::Staff]);
        Sanctum::actingAs($staff);

        $listing = Listing::factory()->create([
            'source' => 'azubiyo',
            'apply_url' => null,
        ]);

        $this->putJson("/api/v1/listings/{$listing->id}/apply-url", [
            'applyUrl' => 'https://www.azubiyo.de/stellen/1/bewerben',
        ])->assertStatus(422)->assertJsonPath('code', 'board_only_apply_url');
    }
}
