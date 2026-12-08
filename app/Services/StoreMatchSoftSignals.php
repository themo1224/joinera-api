<?php

namespace App\Services;

use App\Models\CandidateListingMatch;
use App\Models\Listing;
use App\Models\Profile;

class StoreMatchSoftSignals
{
    public function __construct(
        private readonly EvaluateMatchSoftSignals $evaluator = new EvaluateMatchSoftSignals,
    ) {
    }

    public function handle(CandidateListingMatch $match, Profile $profile, Listing $listing): CandidateListingMatch
    {
        $result = $this->evaluator->handle($profile, $listing);

        $match->soft_signals = $result['soft_signals'];
        $match->rank_score = $this->rankScore($result['soft_signals']);
        $match->ranked_at = now();
        $match->save();

        return $match->refresh();
    }

    /**
     * Goal-occupation-first bands with location nudge.
     * Adjacent ladder (e.g. Helfer vs Pflegefachkraft) stays below the default ~60% floor.
     *
     * @param  array<string, mixed>|null  $softSignals
     */
    private function rankScore(?array $softSignals): int
    {
        $position = is_array($softSignals['position'] ?? null) ? $softSignals['position'] : null;
        $quality = is_string($position['quality'] ?? null) ? $position['quality'] : null;

        $score = match ($quality) {
            'strong' => 92,
            'partial' => 78,
            'adjacent' => 45,
            'none' => 42,
            default => 50,
        };

        $location = is_array($softSignals['location'] ?? null) ? $softSignals['location'] : null;
        $locationFit = is_string($location['fit'] ?? null) ? $location['fit'] : null;
        if ($locationFit === 'city_match') {
            $score += 8;
        } elseif ($locationFit === 'city_mismatch') {
            $score -= 12;
        } elseif ($locationFit === 'relocate_ok') {
            $score -= 4;
        }

        return max(0, min(100, $score));
    }
}
