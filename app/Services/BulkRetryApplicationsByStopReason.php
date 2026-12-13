<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Enums\Role;
use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Services\Apply\ApplyRetryCircuitBreaker;

class BulkRetryApplicationsByStopReason
{
    public function __construct(
        private readonly ApplyRetryCircuitBreaker $circuitBreaker,
        private readonly RetryApplyApplication $retryApplyApplication,
    ) {}

    /**
     * @return array{queued: list<int>, failed: list<array{id: int, code: string}>}
     */
    public function handle(string $stopReason, ?int $limit = null): array
    {
        $limit = min(100, max(1, $limit ?? 25));
        $normalizedTarget = $this->circuitBreaker->normalizeStopReason($stopReason);
        $trimmedTarget = trim($stopReason);

        $latestAttemptIds = ApplyAttempt::query()
            ->selectRaw('MAX(id) as id')
            ->groupBy('application_id')
            ->pluck('id');

        if ($latestAttemptIds->isEmpty()) {
            return ['queued' => [], 'failed' => []];
        }

        /** @var \Illuminate\Support\Collection<int, ApplyAttempt> $latestAttempts */
        $latestAttempts = ApplyAttempt::query()
            ->whereIn('id', $latestAttemptIds)
            ->whereHas('application', function ($query): void {
                $query->whereIn('status', [ApplicationStatus::Applying, ApplicationStatus::Paused])
                    ->whereHas('user', fn ($userQuery) => $userQuery->where('role', Role::User));
            })
            ->with('application')
            ->orderByDesc('id')
            ->get();

        $queued = [];
        $failed = [];

        foreach ($latestAttempts as $attempt) {
            if (count($queued) >= $limit) {
                break;
            }

            if (! $this->stopReasonMatches($attempt->stop_reason, $trimmedTarget, $normalizedTarget)) {
                continue;
            }

            $application = $attempt->application;
            if ($application === null) {
                continue;
            }

            $result = $this->retryApplyApplication->handle($application);
            if ($result['ok']) {
                $queued[] = (int) $application->id;
            } else {
                $failed[] = [
                    'id' => (int) $application->id,
                    'code' => $result['code'],
                ];
            }
        }

        return ['queued' => $queued, 'failed' => $failed];
    }

    private function stopReasonMatches(?string $attemptStopReason, string $trimmedTarget, string $normalizedTarget): bool
    {
        if ($attemptStopReason === null || trim($attemptStopReason) === '') {
            return false;
        }

        $trimmedAttempt = trim($attemptStopReason);

        if (strcasecmp($trimmedAttempt, $trimmedTarget) === 0) {
            return true;
        }

        if ($this->circuitBreaker->normalizeStopReason($attemptStopReason) === $normalizedTarget) {
            return true;
        }

        $prefix = strtolower($normalizedTarget).':';

        return str_starts_with(strtolower($trimmedAttempt), $prefix);
    }
}