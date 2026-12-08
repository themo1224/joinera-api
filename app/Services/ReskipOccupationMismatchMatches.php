<?php

namespace App\Services;

use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Models\CandidateListingMatch;

/**
 * Re-evaluate proposed/review matches that fail the occupation hard rule
 * (preferred_occupation set, title overlap quality = none) via UpsertCandidateListingMatch.
 */
class ReskipOccupationMismatchMatches
{
    public function __construct(
        private readonly EvaluateMatchHardRules $hardRules,
        private readonly UpsertCandidateListingMatch $upsert,
    ) {
    }

    /**
     * @return int Number of matches rematched (typically flipped to skipped/occupation)
     */
    public function handle(?int $userId = null): int
    {
        $healed = 0;

        $query = CandidateListingMatch::query()
            ->whereIn('status', [MatchStatus::Proposed, MatchStatus::Review])
            ->with(['listing', 'user.profile'])
            ->orderBy('id');

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        $query->chunkById(100, function ($matches) use (&$healed): void {
            foreach ($matches as $match) {
                /** @var CandidateListingMatch $match */
                $user = $match->user;
                $listing = $match->listing;
                $profile = $user?->profile;

                if ($user === null || $listing === null || $profile === null) {
                    continue;
                }

                $hard = $this->hardRules->handle($profile, $listing);
                if ($hard['eligible'] || $hard['hard_skip_reason'] !== MatchHardSkipReason::Occupation) {
                    continue;
                }

                $updated = $this->upsert->handle($user, $listing);
                if ($updated !== null) {
                    $healed++;
                }
            }
        });

        return $healed;
    }
}
