<?php

namespace App\Services;

use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Models\CandidateListingMatch;
use App\Models\Listing;
use App\Models\User;
use App\Support\IndustryTaxonomy;

class UpsertCandidateListingMatch
{
    public function __construct(
        private readonly ResolveCandidateEligibility $eligibility,
        private readonly EvaluateMatchHardRules $hardRules,
        private readonly StoreMatchSoftSignals $storeSoftSignals,
        private readonly CreateQueuedApplicationFromMatch $createQueuedApplication,
    ) {
    }

    public function handle(User $user, Listing $listing): ?CandidateListingMatch
    {
        $gate = $this->eligibility->handle($user);

        if (! $gate['eligible']) {
            return null;
        }

        $user->loadMissing('profile');
        $profile = $user->profile;

        if ($profile === null) {
            return null;
        }

        $this->fillMissingCategoryFromTitle($listing);

        $hard = $this->hardRules->handle($profile, $listing);

        /** @var CandidateListingMatch|null $existing */
        $existing = CandidateListingMatch::query()
            ->where('user_id', $user->id)
            ->where('listing_id', $listing->id)
            ->first();

        $forceQueued = $existing !== null && $existing->force_queued_at !== null;
        $alreadyQueued = $existing !== null && $existing->status === MatchStatus::Queued;
        $stickyNotAFit = $existing !== null
            && $existing->status === MatchStatus::Skipped
            && $existing->hard_skip_reason === MatchHardSkipReason::NotAFit;
        $applyUrlBlocked = $hard['hard_skip_reason'] === MatchHardSkipReason::MissingCompanyApplyUrl;

        if ($stickyNotAFit) {
            $status = MatchStatus::Skipped;
            $hardSkipReason = MatchHardSkipReason::NotAFit;
            $queuedAt = null;
        } elseif (! $applyUrlBlocked && ($forceQueued || ($alreadyQueued && $hard['eligible']))) {
            $status = MatchStatus::Queued;
            $hardSkipReason = null;
            $queuedAt = $existing->queued_at ?? now();
        } elseif ($hard['eligible']) {
            $status = $this->hardRules->isIndustryUnclear($profile, $listing)
                ? MatchStatus::Review
                : MatchStatus::Proposed;
            $hardSkipReason = null;
            $queuedAt = null;
        } else {
            $status = MatchStatus::Skipped;
            $hardSkipReason = $hard['hard_skip_reason'];
            $queuedAt = null;
        }

        $match = CandidateListingMatch::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'listing_id' => $listing->id,
            ],
            [
                'status' => $status,
                'hard_skip_reason' => $hardSkipReason,
                'queued_at' => $queuedAt,
                'force_queued_by' => $existing?->force_queued_by,
                'force_queued_at' => $existing?->force_queued_at,
                'force_queue_reason' => $existing?->force_queue_reason,
                'force_queued_from_hard_skip_reason' => $existing?->force_queued_from_hard_skip_reason,
            ],
        );

        $match = $this->storeSoftSignals->handle($match, $profile, $listing);

        // Applications are created only after staff queues (or force-queues) a match.
        if ($match->status === MatchStatus::Queued) {
            $this->createQueuedApplication->handle($match);
        }

        return $match;
    }

    private function fillMissingCategoryFromTitle(Listing $listing): void
    {
        $category = is_string($listing->category) ? trim($listing->category) : '';
        if ($category !== '') {
            return;
        }

        $inferred = IndustryTaxonomy::inferCategoryFromTitle(
            is_string($listing->title) ? $listing->title : null,
        );
        if ($inferred === null) {
            return;
        }

        $listing->category = $inferred;
        $listing->save();
    }
}
