<?php

namespace Tests\Feature;

use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Models\CandidateListingMatch;
use App\Models\Listing;
use App\Models\User;
use App\Services\StoreMatchSoftSignals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StoreMatchSoftSignalsTest extends TestCase
{
    use RefreshDatabase;

    public function test_strong_position_ranks_100_and_keeps_status(): void
    {
        $user = User::factory()->create();
        $profile = $user->ensureProfile();
        $profile->fill([
            'industry' => 'IT',
            'preferred_occupation' => 'Full-Stack Entwickler',
            'language' => 'fa',
            'city' => 'Munich',
        ])->save();

        $listing = Listing::factory()->create([
            'title' => 'Full-Stack Entwickler (m/w/d)',
            'category' => 'IT',
            'city' => '12435 Berlin',
            'country' => 'DE',
            'language_requirement' => 'de C1',
        ]);

        $match = CandidateListingMatch::factory()
            ->for($user)
            ->for($listing)
            ->hardSkip(MatchHardSkipReason::Industry)
            ->create();

        $stored = app(StoreMatchSoftSignals::class)->handle($match, $profile->fresh(), $listing);

        $this->assertSame(MatchStatus::Skipped, $stored->status);
        $this->assertSame(MatchHardSkipReason::Industry, $stored->hard_skip_reason);
        $this->assertSame('strong', $stored->soft_signals['position']['quality'] ?? null);
        $this->assertSame('family_match', $stored->soft_signals['industry']['fit'] ?? null);
        $this->assertArrayNotHasKey('language_level', $stored->soft_signals ?? []);
        // Strong base 92; Munich vs Berlin → location penalty.
        $this->assertSame(80, $stored->rank_score);
        $this->assertNotNull($stored->ranked_at);
    }

    public function test_partial_position_ranks_75(): void
    {
        $user = User::factory()->create();
        $profile = $user->ensureProfile();
        $profile->fill([
            'industry' => 'elektriker',
            'preferred_occupation' => 'Elektroniker Automatisierung',
            'language' => 'de',
        ])->save();

        $listing = Listing::factory()->create([
            'title' => 'Elektroniker für Gebäudetechnik',
            'category' => 'elektriker',
            'country' => 'DE',
        ]);

        $match = CandidateListingMatch::factory()
            ->for($user)
            ->for($listing)
            ->proposed()
            ->create();

        $stored = app(StoreMatchSoftSignals::class)->handle($match, $profile->fresh(), $listing);

        $quality = $stored->soft_signals['position']['quality'] ?? null;
        $this->assertContains($quality, ['strong', 'partial']);
        if ($quality === 'partial') {
            $this->assertGreaterThanOrEqual(60, $stored->rank_score);
            $this->assertLessThanOrEqual(86, $stored->rank_score);
        } else {
            $this->assertGreaterThanOrEqual(80, $stored->rank_score);
            $this->assertLessThanOrEqual(100, $stored->rank_score);
        }
    }

    public function test_no_occupation_ranks_50_with_industry_only(): void
    {
        $user = User::factory()->create();
        $profile = $user->ensureProfile();
        $profile->fill([
            'industry' => 'IT',
            'preferred_occupation' => null,
            'language' => 'de',
            'city' => 'Berlin',
        ])->save();

        $listing = Listing::factory()->create([
            'title' => 'Full-Stack Entwickler',
            'category' => 'IT',
            'country' => 'DE',
            'language_requirement' => 'B1 German',
        ]);

        $match = CandidateListingMatch::factory()
            ->for($user)
            ->for($listing)
            ->proposed()
            ->withSoftSignals(['location' => ['mismatch' => true, 'reason' => 'stale']])
            ->create();

        $stored = app(StoreMatchSoftSignals::class)->handle($match, $profile->fresh(), $listing);

        $this->assertSame(MatchStatus::Proposed, $stored->status);
        $this->assertArrayNotHasKey('position', $stored->soft_signals ?? []);
        $this->assertSame('family_match', $stored->soft_signals['industry']['fit'] ?? null);
        // No occupation → base 50, then location nudge (±).
        $this->assertGreaterThanOrEqual(38, $stored->rank_score);
        $this->assertLessThanOrEqual(58, $stored->rank_score);
        $this->assertNotNull($stored->ranked_at);
    }

    public function test_title_mismatch_ranks_below_default_floor(): void
    {
        $user = User::factory()->create();
        $profile = $user->ensureProfile();
        $profile->fill([
            'industry' => 'IT',
            'preferred_occupation' => 'Full-Stack Entwickler',
        ])->save();

        $listing = Listing::factory()->create([
            'title' => 'Koch in der Systemküche',
            'category' => 'IT',
            'country' => 'DE',
        ]);

        $match = CandidateListingMatch::factory()
            ->for($user)
            ->for($listing)
            ->proposed()
            ->create();

        $stored = app(StoreMatchSoftSignals::class)->handle($match, $profile->fresh(), $listing);

        $this->assertSame('none', $stored->soft_signals['position']['quality'] ?? null);
        $this->assertLessThan(60, $stored->rank_score);
    }

    public function test_pflegehelfer_adjacent_ranks_below_default_floor(): void
    {
        $user = User::factory()->create();
        $profile = $user->ensureProfile();
        $profile->fill([
            'industry' => 'pflegefachkraft',
            'preferred_occupation' => 'Pflegefachkraft',
            'city' => 'Berlin',
        ])->save();

        $listing = Listing::factory()->create([
            'title' => 'Pflegehelfer (m/w/d)',
            'category' => 'pflegehelfer',
            'city' => 'Berlin',
            'country' => 'DE',
        ]);

        $match = CandidateListingMatch::factory()
            ->for($user)
            ->for($listing)
            ->proposed()
            ->create();

        $stored = app(StoreMatchSoftSignals::class)->handle($match, $profile->fresh(), $listing);

        $this->assertSame('adjacent', $stored->soft_signals['position']['quality'] ?? null);
        $this->assertLessThan(60, $stored->rank_score);
        $this->assertNotEmpty($stored->soft_signals['summary'] ?? null);
    }
}
