<?php

namespace App\Services;

use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Exceptions\MatchNotRejectableException;
use App\Models\CandidateListingMatch;

class MarkMatchNotAFit
{
    public function handle(CandidateListingMatch $match): CandidateListingMatch
    {
        if (! in_array($match->status, [MatchStatus::Proposed, MatchStatus::Review], true)) {
            throw new MatchNotRejectableException;
        }

        $match->status = MatchStatus::Skipped;
        $match->hard_skip_reason = MatchHardSkipReason::NotAFit;
        $match->queued_at = null;
        $match->save();

        return $match->fresh(['user', 'listing', 'application', 'forceQueuedBy']) ?? $match;
    }
}
