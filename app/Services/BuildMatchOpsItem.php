<?php

namespace App\Services;

use App\Enums\ListingKind;
use App\Models\Application;
use App\Models\CandidateListingMatch;
use App\Support\DetectListingPathType;

class BuildMatchOpsItem
{
    public function __construct(
        private readonly DetectListingPathType $detectPathType = new DetectListingPathType,
    ) {
    }

    /**
     * @return array{
     *     id: int,
     *     userId: int,
     *     listingId: int,
     *     status: string,
     *     hardSkipReason: string|null,
     *     softSignals: array<string, mixed>|null,
     *     rankScore: int|null,
     *     queuedAt: string|null,
     *     forceQueuedBy: int|null,
     *     forceQueuedAt: string|null,
     *     forceQueueReason: string|null,
     *     forceQueuedFromHardSkipReason: string|null,
     *     applicationId: int|null,
     *     listingTitle: string|null,
     *     listingSource: string|null,
     *     listingCity: string|null,
     *     listingCountry: string|null,
     *     listingCategory: string|null,
     *     listingKind: string|null,
     *     listingPathType: string|null,
     *     userName: string|null,
     *     userEmail: string|null
     * }
     */
    public function handle(CandidateListingMatch $match): array
    {
        $match->loadMissing(['user', 'listing', 'application']);

        $listing = $match->listing;
        $user = $match->user;
        $application = $match->application;

        $listingKind = null;
        $listingPathType = null;
        if ($listing !== null) {
            $listingKind = $listing->kind instanceof ListingKind
                ? $listing->kind->value
                : (is_string($listing->kind) ? $listing->kind : null);
            $listingPathType = $this->detectPathType->handle($listing);
        }

        return [
            'id' => $match->id,
            'userId' => $match->user_id,
            'listingId' => $match->listing_id,
            'status' => $match->status->value,
            'hardSkipReason' => $match->hard_skip_reason?->value,
            'softSignals' => $match->soft_signals,
            'rankScore' => $match->rank_score,
            'queuedAt' => $match->queued_at?->toISOString(),
            'forceQueuedBy' => $match->force_queued_by,
            'forceQueuedAt' => $match->force_queued_at?->toISOString(),
            'forceQueueReason' => is_string($match->force_queue_reason) ? $match->force_queue_reason : null,
            'forceQueuedFromHardSkipReason' => $match->force_queued_from_hard_skip_reason?->value,
            'applicationId' => $application?->id,
            'listingTitle' => $listing?->title,
            'listingSource' => $listing?->source,
            'listingCity' => $listing?->city,
            'listingCountry' => $listing?->country,
            'listingCategory' => $listing?->category,
            'listingKind' => $listingKind,
            'listingPathType' => $listingPathType,
            'userName' => $user?->name,
            'userEmail' => $user?->email,
        ];
    }

    /**
     * @return array{
     *     id: int,
     *     status: string,
     *     site: string,
     *     userId: int,
     *     listingId: int,
     *     candidateListingMatchId: int|null
     * }
     */
    public function applicationPayload(Application $application): array
    {
        return [
            'id' => $application->id,
            'status' => $application->status->value,
            'site' => $application->site,
            'userId' => $application->user_id,
            'listingId' => $application->listing_id,
            'candidateListingMatchId' => $application->candidate_listing_match_id,
        ];
    }
}
