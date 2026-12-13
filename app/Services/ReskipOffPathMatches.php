<?php

namespace App\Services;

use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Models\CandidateListingMatch;
use App\Support\IndustryTaxonomy;

/**
 * Re-evaluate proposed/review matches whose listing is outside taxonomy paths.
 */
class ReskipOffPathMatches
{
    public function __construct(
        private readonly UpsertCandidateListingMatch $upsert,
    ) {
    }

    /**
     * @return int Number of matches rematched (typically flipped to skipped/off_path)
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

                if ($user === null || $listing === null) {
                    continue;
                }

                $title = is_string($listing->title) ? $listing->title : null;
                $category = is_string($listing->category) ? $listing->category : null;

                if (IndustryTaxonomy::isOnPathListing($title, $category)) {
                    continue;
                }

                $updated = $this->upsert->handle($user, $listing);
                if ($updated !== null && $updated->hard_skip_reason === MatchHardSkipReason::OffPath) {
                    $healed++;
                } elseif ($updated !== null && $updated->status === MatchStatus::Skipped) {
                    $healed++;
                }
            }
        });

        return $healed;
    }
}
