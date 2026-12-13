<?php

namespace Tests\Feature;

use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Models\CandidateListingMatch;
use App\Models\Listing;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SkipMatchesMissingCompanyApplyUrlCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_skips_missing_and_weak_proposed_and_review_matches(): void
    {
        $user = User::factory()->create();

        $missing = CandidateListingMatch::factory()->for($user)->for(
            Listing::factory()->forSource('azubiyo')->create([
                'apply_url' => null,
                'url' => 'https://www.azubiyo.de/stellenanzeigen/missing-apply/',
            ]),
        )->proposed()->create();

        $weak = CandidateListingMatch::factory()->for($user)->for(
            Listing::factory()->forSource('arbeitsagentur.de')->create([
                'apply_url' => 'https://www.sbh-nordost.de/de',
                'url' => 'https://www.arbeitsagentur.de/ausbildungssuche/ausbildungsangebot/2',
            ]),
        )->create([
            'status' => MatchStatus::Review,
            'hard_skip_reason' => null,
            'queued_at' => null,
        ]);

        $usable = CandidateListingMatch::factory()->for($user)->for(
            Listing::factory()->forSource('ausbildung.de')->create([
                'apply_url' => 'https://karriere.firma.example.test/jobs/1/apply',
            ]),
        )->proposed()->create();

        $queuedWeak = CandidateListingMatch::factory()->for($user)->for(
            Listing::factory()->forSource('azubiyo')->create([
                'apply_url' => 'mailto:bewerbung@firma.example.test',
            ]),
        )->queued()->create();

        $this->artisan('matches:skip-missing-company-apply-url', [
            '--user' => $user->id,
        ])->assertSuccessful();

        $this->assertSame(MatchStatus::Skipped, $missing->fresh()->status);
        $this->assertSame(MatchHardSkipReason::MissingCompanyApplyUrl, $missing->fresh()->hard_skip_reason);
        $this->assertNull($missing->fresh()->queued_at);

        $this->assertSame(MatchStatus::Skipped, $weak->fresh()->status);
        $this->assertSame(MatchHardSkipReason::MissingCompanyApplyUrl, $weak->fresh()->hard_skip_reason);

        $this->assertSame(MatchStatus::Proposed, $usable->fresh()->status);
        $this->assertNull($usable->fresh()->hard_skip_reason);

        $this->assertSame(MatchStatus::Queued, $queuedWeak->fresh()->status);
    }
}
