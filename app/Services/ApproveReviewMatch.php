<?php

namespace App\Services;

use App\Enums\MatchStatus;
use App\Exceptions\MatchNotInReviewException;
use App\Models\CandidateListingMatch;

class ApproveReviewMatch
{
    public function handle(CandidateListingMatch $match): CandidateListingMatch
    {
        if ($match->status !== MatchStatus::Review) {
            throw new MatchNotInReviewException;
        }

        $match->status = MatchStatus::Proposed;
        $match->hard_skip_reason = null;
        $match->save();

        return $match->fresh(['user', 'listing', 'application', 'forceQueuedBy']) ?? $match;
    }
}
