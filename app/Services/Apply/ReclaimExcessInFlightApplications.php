<?php

namespace App\Services\Apply;

use App\Enums\ApplicationStatus;
use App\Enums\ApplyAttemptKind;
use App\Events\ApplicationStatusChanged;
use App\Models\Application;
use App\Models\ApplyAttempt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Demote surplus preparing_docs/applying applications back to queued so only
 * max_in_flight holders remain. Does not invent submitted/success or delete data.
 */
class ReclaimExcessInFlightApplications
{
    public const STOP_REASON = 'serial_gate_reclaim';

    public function __construct(
        private readonly ApplyInFlightGate $gate = new ApplyInFlightGate,
    ) {}

    /**
     * @return array{kept: list<int>, demoted: list<int>, claims_closed: int}
     */
    public function handle(): array
    {
        return $this->gate->withGateLock(function (): array {
            $max = $this->gate->maxInFlight();

            /** @var list<Application> $holders */
            $holders = Application::query()
                ->whereIn('status', [ApplicationStatus::PreparingDocs, ApplicationStatus::Applying])
                ->orderBy('id')
                ->get()
                ->all();

            if (count($holders) <= $max) {
                return ['kept' => array_map(fn (Application $a) => (int) $a->id, $holders), 'demoted' => [], 'claims_closed' => 0];
            }

            usort($holders, function (Application $a, Application $b): int {
                $scoreA = $this->keeperScore($a);
                $scoreB = $this->keeperScore($b);
                if ($scoreA !== $scoreB) {
                    return $scoreB <=> $scoreA;
                }

                return ((int) $a->id) <=> ((int) $b->id);
            });

            $kept = array_slice($holders, 0, $max);
            $excess = array_slice($holders, $max);
            $keptIds = array_map(fn (Application $a) => (int) $a->id, $kept);
            $demoted = [];
            $claimsClosed = 0;

            foreach ($excess as $application) {
                $claimsClosed += $this->closeOpenClaims((int) $application->id);
                $this->demoteToQueued($application);
                $demoted[] = (int) $application->id;
            }

            Log::info('apply.serial_reclaim_excess', [
                'kept' => $keptIds,
                'demoted' => $demoted,
                'claims_closed' => $claimsClosed,
                'max_in_flight' => $max,
            ]);

            return [
                'kept' => $keptIds,
                'demoted' => $demoted,
                'claims_closed' => $claimsClosed,
            ];
        });
    }

    private function keeperScore(Application $application): int
    {
        $score = 0;

        $hasOpenClaim = ApplyAttempt::query()
            ->where('application_id', $application->id)
            ->whereNull('kind')
            ->exists();

        if ($hasOpenClaim) {
            $score += 100;
        }

        if ($application->status === ApplicationStatus::Applying) {
            $score += 10;
        }

        $attemptCount = ApplyAttempt::query()
            ->where('application_id', $application->id)
            ->count();

        $score += min(9, $attemptCount);

        return $score;
    }

    private function closeOpenClaims(int $applicationId): int
    {
        $closed = 0;
        $open = ApplyAttempt::query()
            ->where('application_id', $applicationId)
            ->whereNull('kind')
            ->get();

        foreach ($open as $attempt) {
            $attempt->kind = ApplyAttemptKind::Retryable;
            $attempt->stop_reason = self::STOP_REASON;
            $attempt->save();
            $closed++;
        }

        return $closed;
    }

    private function demoteToQueued(Application $application): void
    {
        DB::transaction(function () use ($application): void {
            /** @var Application $locked */
            $locked = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [ApplicationStatus::PreparingDocs, ApplicationStatus::Applying], true)) {
                return;
            }

            $from = $locked->status->value;
            $locked->status = ApplicationStatus::Queued;
            $locked->save();

            ApplicationStatusChanged::dispatch(
                $locked->id,
                $from,
                ApplicationStatus::Queued->value,
            );

            $application->refresh();
        });
    }
}
