<?php

namespace App\Services;

use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Models\CandidateListingMatch;
use App\Support\ApplyUrlPreference;

/**
 * Move proposed/review matches that Mode B cannot open onto skipped so Staff
 * never sees or queues board-only / missing company apply URLs.
 */
class SkipMatchesMissingCompanyApplyUrl
{
    /**
     * @return int Number of matches hard-skipped
     */
    public function handle(?int $userId = null): int
    {
        $skipped = 0;

        $query = CandidateListingMatch::query()
            ->whereIn('status', [MatchStatus::Proposed, MatchStatus::Review])
            ->with('listing')
            ->orderBy('id');

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        $query->chunkById(100, function ($matches) use (&$skipped): void {
            foreach ($matches as $match) {
                /** @var CandidateListingMatch $match */
                if (! $this->lacksUsableCompanyApplyUrl($match)) {
                    continue;
                }

                $match->status = MatchStatus::Skipped;
                $match->hard_skip_reason = MatchHardSkipReason::MissingCompanyApplyUrl;
                $match->queued_at = null;
                $match->save();
                $skipped++;
            }
        });

        return $skipped;
    }

    public function lacksUsableCompanyApplyUrl(CandidateListingMatch $match): bool
    {
        $listing = $match->listing;

        if ($listing === null) {
            return true;
        }

        $url = ApplyUrlPreference::listingApplyUrl(
            is_string($listing->apply_url) ? $listing->apply_url : null,
            is_string($listing->url) ? $listing->url : null,
        );

        return ApplyUrlPreference::companyApplyUrlIssue((string) $listing->source, $url) !== null;
    }
}
