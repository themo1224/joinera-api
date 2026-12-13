<?php

namespace App\Services;

use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Enums\Role;
use App\Models\CandidateListingMatch;
use App\Models\Listing;
use App\Models\User;
use App\Support\ApplyUrlPreference;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AssignListingsToApplicants
{
    public const DEFAULT_REASON = 'Manual assign from Listings';

    public function __construct(
        private readonly UpsertCandidateListingMatch $upsertMatch,
        private readonly CreateQueuedApplicationFromMatch $createQueuedApplication,
        private readonly ResolveApplyCapUsage $resolveApplyCapUsage,
    ) {
    }

    /**
     * @param  list<int>  $listingIds
     * @param  list<int>  $userIds
     * @return array{
     *     results: list<array{
     *         userId: int,
     *         listingId: int,
     *         ok: bool,
     *         code: string|null,
     *         applicationId: int|null,
     *         matchId: int|null
     *     }>,
     *     summary: array{ok: int, failed: int, alreadyQueued: int}
     * }
     */
    public function handle(User $actor, array $listingIds, array $userIds, ?string $reason = null): array
    {
        $reason = trim((string) ($reason ?? self::DEFAULT_REASON));
        if ($reason === '') {
            $reason = self::DEFAULT_REASON;
        }
        $reason = mb_substr($reason, 0, 500);

        $listingIds = array_values(array_unique(array_map('intval', $listingIds)));
        $userIds = array_values(array_unique(array_map('intval', $userIds)));

        if ($listingIds === [] || $userIds === []) {
            throw new InvalidArgumentException('assign_empty');
        }

        if (count($listingIds) > 50 || count($userIds) > 50) {
            throw new InvalidArgumentException('assign_too_many');
        }

        /** @var \Illuminate\Database\Eloquent\Collection<int, Listing> $listings */
        $listings = Listing::query()->whereIn('id', $listingIds)->get()->keyBy('id');
        /** @var \Illuminate\Database\Eloquent\Collection<int, User> $candidates */
        $candidates = User::query()
            ->where('role', Role::User)
            ->whereIn('id', $userIds)
            ->get()
            ->keyBy('id');

        $results = [];
        $ok = 0;
        $failed = 0;
        $alreadyQueued = 0;

        foreach ($userIds as $userId) {
            $candidate = $candidates->get($userId);
            if ($candidate === null) {
                foreach ($listingIds as $listingId) {
                    $results[] = $this->pairResult($userId, $listingId, false, 'user_not_found');
                    $failed++;
                }

                continue;
            }

            foreach ($listingIds as $listingId) {
                $listing = $listings->get($listingId);
                if ($listing === null) {
                    $results[] = $this->pairResult($userId, $listingId, false, 'listing_not_found');
                    $failed++;

                    continue;
                }

                $pair = $this->assignPair($actor, $candidate, $listing, $reason);
                $results[] = $pair;

                if ($pair['ok'] && $pair['code'] === 'already_queued') {
                    $alreadyQueued++;
                    $ok++;
                } elseif ($pair['ok']) {
                    $ok++;
                } else {
                    $failed++;
                }
            }
        }

        return [
            'results' => $results,
            'summary' => [
                'ok' => $ok,
                'failed' => $failed,
                'alreadyQueued' => $alreadyQueued,
            ],
        ];
    }

    /**
     * @return array{
     *     userId: int,
     *     listingId: int,
     *     ok: bool,
     *     code: string|null,
     *     applicationId: int|null,
     *     matchId: int|null
     * }
     */
    private function assignPair(User $actor, User $candidate, Listing $listing, string $reason): array
    {
        $applyUrlIssue = $this->companyApplyUrlIssue($listing);
        if ($applyUrlIssue !== null) {
            return $this->pairResult(
                (int) $candidate->id,
                (int) $listing->id,
                false,
                $applyUrlIssue,
            );
        }

        try {
            return DB::transaction(function () use ($actor, $candidate, $listing, $reason): array {
                $applyCap = $this->resolveApplyCapUsage->handle($candidate);

                $match = $this->ensureMatch($candidate, $listing);
                $match = CandidateListingMatch::query()
                    ->whereKey($match->id)
                    ->lockForUpdate()
                    ->first() ?? $match;
                $match->loadMissing('application');

                if ($match->status === MatchStatus::Queued) {
                    $applicationId = $match->application?->id;
                    if ($applicationId === null) {
                        $application = $this->createQueuedApplication->handle($match);
                        $applicationId = $application?->id;
                    }

                    return $this->pairResult(
                        (int) $candidate->id,
                        (int) $listing->id,
                        true,
                        'already_queued',
                        $applicationId,
                        (int) $match->id,
                    );
                }

                if ($applyCap['remaining'] < 1) {
                    return $this->pairResult(
                        (int) $candidate->id,
                        (int) $listing->id,
                        false,
                        'apply_cap_exceeded',
                        null,
                        (int) $match->id,
                    );
                }

                $priorHardSkip = $match->hard_skip_reason;
                $match->status = MatchStatus::Queued;
                $match->force_queued_from_hard_skip_reason = $priorHardSkip;
                $match->hard_skip_reason = null;
                $match->queued_at = $match->queued_at ?? now();
                $match->force_queued_by = $actor->id;
                $match->force_queued_at = now();
                $match->force_queue_reason = $reason;
                $match->save();

                $application = $this->createQueuedApplication->handle($match->fresh() ?? $match);
                if ($application === null) {
                    return $this->pairResult(
                        (int) $candidate->id,
                        (int) $listing->id,
                        false,
                        'application_failed',
                        null,
                        (int) $match->id,
                    );
                }

                return $this->pairResult(
                    (int) $candidate->id,
                    (int) $listing->id,
                    true,
                    'queued',
                    (int) $application->id,
                    (int) $match->id,
                );
            });
        } catch (\Throwable) {
            return $this->pairResult(
                (int) $candidate->id,
                (int) $listing->id,
                false,
                'assign_failed',
            );
        }
    }

    private function ensureMatch(User $candidate, Listing $listing): CandidateListingMatch
    {
        /** @var CandidateListingMatch|null $existing */
        $existing = CandidateListingMatch::query()
            ->where('user_id', $candidate->id)
            ->where('listing_id', $listing->id)
            ->first();

        // Do not re-run upsert on queued rows — hard rules can demote them.
        if ($existing !== null && $existing->status === MatchStatus::Queued) {
            return $existing;
        }

        $match = $this->upsertMatch->handle($candidate, $listing);
        if ($match !== null) {
            return $match;
        }

        return CandidateListingMatch::query()->updateOrCreate(
            [
                'user_id' => $candidate->id,
                'listing_id' => $listing->id,
            ],
            [
                'status' => MatchStatus::Skipped,
                'hard_skip_reason' => MatchHardSkipReason::Industry,
                'queued_at' => null,
            ],
        );
    }

    private function companyApplyUrlIssue(Listing $listing): ?string
    {
        $url = ApplyUrlPreference::listingApplyUrl(
            is_string($listing->apply_url) ? $listing->apply_url : null,
            is_string($listing->url) ? $listing->url : null,
        );

        return ApplyUrlPreference::companyApplyUrlIssue((string) $listing->source, $url);
    }

    /**
     * @return array{
     *     userId: int,
     *     listingId: int,
     *     ok: bool,
     *     code: string|null,
     *     applicationId: int|null,
     *     matchId: int|null
     * }
     */
    private function pairResult(
        int $userId,
        int $listingId,
        bool $ok,
        ?string $code = null,
        ?int $applicationId = null,
        ?int $matchId = null,
    ): array {
        return [
            'userId' => $userId,
            'listingId' => $listingId,
            'ok' => $ok,
            'code' => $code,
            'applicationId' => $applicationId,
            'matchId' => $matchId,
        ];
    }
}
