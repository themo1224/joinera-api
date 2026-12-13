<?php

namespace App\Services;

use App\Enums\MatchStatus;
use App\Enums\Role;
use App\Exceptions\ApplyCapExceededException;
use App\Exceptions\ForceQueueHardSkipBlockedException;
use App\Exceptions\ForceQueueReasonRequiredException;
use App\Exceptions\MatchNotSkippedException;
use App\Exceptions\MissingCompanyApplyUrlException;
use App\Models\Application;
use App\Models\CandidateListingMatch;
use App\Models\User;
use App\Support\ApplyUrlPreference;
use RuntimeException;

class ForceQueueCandidateListingMatch
{
    public function __construct(
        private readonly CreateQueuedApplicationFromMatch $createQueuedApplication,
        private readonly ResolveApplyCapUsage $resolveApplyCapUsage,
    ) {
    }

    /**
     * @return array{
     *     match: CandidateListingMatch,
     *     application: Application,
     *     applyCap: array{cap: int, window: string, used: int, remaining: int}
     * }
     */
    public function handle(CandidateListingMatch $match, User $actor, string $reason): array
    {
        if ($match->status !== MatchStatus::Skipped) {
            throw new MatchNotSkippedException;
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw new ForceQueueReasonRequiredException;
        }

        $match->loadMissing('user');
        $candidate = $match->user;

        if ($candidate === null) {
            throw new RuntimeException('force_queue_missing_user');
        }

        $applyCap = $this->resolveApplyCapUsage->handle($candidate);

        if ($applyCap['remaining'] < 1) {
            throw new ApplyCapExceededException($applyCap);
        }

        $match->loadMissing('listing');
        $listing = $match->listing;

        if ($listing === null) {
            throw new MissingCompanyApplyUrlException;
        }

        $url = ApplyUrlPreference::listingApplyUrl(
            is_string($listing->apply_url) ? $listing->apply_url : null,
            is_string($listing->url) ? $listing->url : null,
        );

        $applyUrlIssue = ApplyUrlPreference::companyApplyUrlIssue((string) $listing->source, $url);

        if ($applyUrlIssue !== null) {
            throw new MissingCompanyApplyUrlException($applyUrlIssue, $applyUrlIssue);
        }

        $priorHardSkip = $match->hard_skip_reason;
        if (
            $priorHardSkip !== null
            && $priorHardSkip->requiresAdminForceQueueOverride()
            && $actor->role !== Role::Admin
        ) {
            throw new ForceQueueHardSkipBlockedException($priorHardSkip);
        }

        $match->status = MatchStatus::Queued;
        $match->force_queued_from_hard_skip_reason = $priorHardSkip;
        $match->hard_skip_reason = null;
        $match->queued_at = $match->queued_at ?? now();
        $match->force_queued_by = $actor->id;
        $match->force_queued_at = now();
        $match->force_queue_reason = mb_substr($reason, 0, 500);
        $match->save();

        $application = $this->createQueuedApplication->handle($match->fresh() ?? $match);

        if ($application === null) {
            throw new RuntimeException('force_queue_application_failed');
        }

        $match = $match->fresh(['user', 'listing', 'application', 'forceQueuedBy']) ?? $match;

        return [
            'match' => $match,
            'application' => $application,
            'applyCap' => $this->resolveApplyCapUsage->handle($candidate),
        ];
    }
}
