<?php

namespace App\Services;

use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Exceptions\MatchNotInReviewException;
use App\Models\CandidateListingMatch;

class ApproveReviewMatch
{
    public function __construct(
        private readonly SkipMatchesMissingCompanyApplyUrl $skipMissingCompanyApplyUrl,
    ) {
    }

    public function handle(CandidateListingMatch $match): CandidateListingMatch
    {
        if ($match->status !== MatchStatus::Review) {
            throw new MatchNotInReviewException;
        }

        $match->loadMissing('listing');

        if ($this->skipMissingCompanyApplyUrl->lacksUsableCompanyApplyUrl($match)) {
            $match->status = MatchStatus::Skipped;
            $match->hard_skip_reason = MatchHardSkipReason::MissingCompanyApplyUrl;
            $match->queued_at = null;
            $match->save();

            return $match->fresh(['user', 'listing', 'application', 'forceQueuedBy']) ?? $match;
        }

        $match->status = MatchStatus::Proposed;
        $match->hard_skip_reason = null;
        $match->save();

        return $match->fresh(['user', 'listing', 'application', 'forceQueuedBy']) ?? $match;
    }
}
