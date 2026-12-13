<?php

namespace App\Services\Apply;

use App\Enums\ApplicationStatus;
use App\Enums\ApplyAttemptKind;
use App\Models\Application;
use App\Models\ApplyAttempt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Finalize orphan open ApplyAttempts (kind null) after Mode B unique/overlap windows expire.
 * Metric #8 — also escalate stuck applying apps with no progress to Staff-visible pause.
 */
class ReclaimStaleApplyAttempts
{
    /** Seconds — above SubmitApplicationJob uniqueFor / WithoutOverlapping expireAfter (900). */
    public const STALE_AFTER_SECONDS = 1200;

    public const STOP_REASON = 'stale_claim';

    public function __construct(
        private readonly ApplyRetryCircuitBreaker $circuitBreaker = new ApplyRetryCircuitBreaker,
    ) {}

    /**
     * @return array{reclaimed: int, attemptIds: list<int>, escalated: int, escalatedApplicationIds: list<int>}
     */
    public function handle(?int $staleAfterSeconds = null): array
    {
        $seconds = $staleAfterSeconds ?? self::STALE_AFTER_SECONDS;
        $cutoff = now()->subSeconds(max(1, $seconds));

        $ids = ApplyAttempt::query()
            ->whereNull('kind')
            ->where('updated_at', '<', $cutoff)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $reclaimed = [];
        $touchedApplicationIds = [];

        foreach ($ids as $attemptId) {
            $applicationId = null;
            $did = DB::transaction(function () use ($attemptId, &$applicationId): bool {
                /** @var ApplyAttempt|null $attempt */
                $attempt = ApplyAttempt::query()->whereKey($attemptId)->lockForUpdate()->first();
                if ($attempt === null || $attempt->kind !== null) {
                    return false;
                }

                $applicationId = (int) $attempt->application_id;
                $attempt->kind = ApplyAttemptKind::Retryable;
                $attempt->stop_reason = self::STOP_REASON;
                $attempt->confirmation_reference = null;
                $attempt->save();

                return true;
            });

            if ($did) {
                $reclaimed[] = $attemptId;
                if (is_int($applicationId)) {
                    $touchedApplicationIds[$applicationId] = true;
                }
            }
        }

        if ($reclaimed !== []) {
            Log::info('apply.reclaim_stale_attempts', [
                'count' => count($reclaimed),
                'attempt_ids' => $reclaimed,
            ]);
        }

        $escalated = $this->escalateStuckApplying(array_keys($touchedApplicationIds));

        return [
            'reclaimed' => count($reclaimed),
            'attemptIds' => $reclaimed,
            'escalated' => count($escalated),
            'escalatedApplicationIds' => $escalated,
        ];
    }

    /**
     * Pause applying apps with no open attempt and no recent progress.
     *
     * @param  list<int>  $preferApplicationIds  Apps whose open attempts were just reclaimed (escalate immediately).
     * @return list<int>
     */
    private function escalateStuckApplying(array $preferApplicationIds): array
    {
        $staleSeconds = $this->circuitBreaker->staleApplyingSeconds();
        $staleCutoff = now()->subSeconds($staleSeconds);
        $escalated = [];

        $candidateIds = array_values(array_unique(array_merge(
            $preferApplicationIds,
            $this->staleApplyingApplicationIds($staleCutoff),
        )));

        foreach ($candidateIds as $applicationId) {
            $did = $this->escalateOneStuckApplying((int) $applicationId, $preferApplicationIds, $staleCutoff);
            if ($did) {
                $escalated[] = (int) $applicationId;
            }
        }

        if ($escalated !== []) {
            Log::info('apply.escalate_stuck_applying', [
                'count' => count($escalated),
                'application_ids' => $escalated,
            ]);
        }

        return $escalated;
    }

    /**
     * Applying apps with no open attempt whose latest attempt is older than the stale cutoff.
     *
     * @return list<int>
     */
    private function staleApplyingApplicationIds(\Illuminate\Support\Carbon $staleCutoff): array
    {
        $latestIds = ApplyAttempt::query()
            ->selectRaw('MAX(id) as id')
            ->groupBy('application_id')
            ->pluck('id');

        if ($latestIds->isEmpty()) {
            return [];
        }

        return ApplyAttempt::query()
            ->whereIn('id', $latestIds)
            ->where('updated_at', '<', $staleCutoff)
            ->whereNotNull('kind')
            ->whereHas('application', function ($q): void {
                $q->where('status', ApplicationStatus::Applying)
                    ->whereDoesntHave('applyAttempts', fn ($inner) => $inner->whereNull('kind'));
            })
            ->orderBy('application_id')
            ->pluck('application_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @param  list<int>  $preferApplicationIds
     */
    private function escalateOneStuckApplying(
        int $applicationId,
        array $preferApplicationIds,
        \Illuminate\Support\Carbon $staleCutoff,
    ): bool {
        return DB::transaction(function () use ($applicationId, $preferApplicationIds, $staleCutoff): bool {
            /** @var Application|null $application */
            $application = Application::query()->whereKey($applicationId)->lockForUpdate()->first();
            if ($application === null || $application->status !== ApplicationStatus::Applying) {
                return false;
            }

            $openExists = ApplyAttempt::query()
                ->where('application_id', $applicationId)
                ->whereNull('kind')
                ->exists();
            if ($openExists) {
                return false;
            }

            /** @var ApplyAttempt|null $latest */
            $latest = ApplyAttempt::query()
                ->where('application_id', $applicationId)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (
                $latest === null
                || $latest->kind === ApplyAttemptKind::Challenge
                || $latest->kind === ApplyAttemptKind::Success
            ) {
                return false;
            }

            $justReclaimed = in_array($applicationId, $preferApplicationIds, true);
            $isStale = $latest->updated_at !== null && $latest->updated_at->lt($staleCutoff);
            if (! $justReclaimed && ! $isStale) {
                return false;
            }

            $stopReason = (string) ($latest->stop_reason ?? self::STOP_REASON);
            if (
                $latest->kind === ApplyAttemptKind::Retryable
                && $this->circuitBreaker->shouldTrip($applicationId, $stopReason, includeCurrent: true)
            ) {
                $this->circuitBreaker->escalateToChallenge($application, $latest, $stopReason);

                return true;
            }

            $this->circuitBreaker->escalateToChallenge(
                $application,
                $latest,
                ApplyRetryCircuitBreaker::STOP_REASON_STALE_APPLYING,
            );

            return true;
        });
    }
}
