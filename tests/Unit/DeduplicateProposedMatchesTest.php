<?php

namespace Tests\Unit;

use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Models\CandidateListingMatch;
use App\Models\Listing;
use App\Models\User;
use App\Services\DeduplicateProposedMatches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeduplicateProposedMatchesTest extends TestCase
{
    use RefreshDatabase;

    public function test_keeps_highest_score_per_employer_and_title_family(): void
    {
        $user = User::factory()->create();

        $keepListing = Listing::factory()->create([
            'company' => "Victor's Residenz-Hotels",
            'title' => 'Pflegehelfer (m/w/d)',
            'city' => 'Berlin',
            'category' => 'pflegehelfer',
        ]);
        $dupListing = Listing::factory()->create([
            'company' => "Victor's Residenz-Hotels",
            'title' => 'Pflegehelfer / Pflegehilfskraft',
            'city' => 'Hamburg',
            'category' => 'pflegehelfer',
        ]);
        $otherListing = Listing::factory()->create([
            'company' => 'Andere Klinik GmbH',
            'title' => 'Pflegehelfer (m/w/d)',
            'city' => 'Berlin',
            'category' => 'pflegehelfer',
        ]);

        $keep = CandidateListingMatch::factory()->for($user)->for($keepListing)->proposed()->create([
            'rank_score' => 55,
        ]);
        $dup = CandidateListingMatch::factory()->for($user)->for($dupListing)->proposed()->create([
            'rank_score' => 40,
        ]);
        $other = CandidateListingMatch::factory()->for($user)->for($otherListing)->proposed()->create([
            'rank_score' => 50,
        ]);

        $skipped = (new DeduplicateProposedMatches)->handle((int) $user->id);

        $this->assertSame(1, $skipped);
        $this->assertSame(MatchStatus::Proposed, $keep->fresh()->status);
        $this->assertSame(MatchStatus::Skipped, $dup->fresh()->status);
        $this->assertSame(MatchHardSkipReason::DuplicateProgram, $dup->fresh()->hard_skip_reason);
        $this->assertSame(MatchStatus::Proposed, $other->fresh()->status);
    }
}
