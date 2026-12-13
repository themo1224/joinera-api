<?php

namespace App\Services\Apply;

use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\ApplyAttempt;
use Illuminate\Support\Facades\DB;

/**
 * Global Mode B single-flight gate (JOINERA_APPLY_MAX_IN_FLIGHT).
 *
 * An application occupies a slot when status is preparing_docs/applying
 * or it holds an open ApplyAttempt (kind null). Postgres uses an advisory
 * transaction lock; SQLite/tests rely on the surrounding transaction only.
 */
class ApplyInFlightGate
{
    /** Stable 64-bit key for pg_advisory_xact_lock (joinera:apply:in_flight). */
    public const ADVISORY_LOCK_KEY = 0x4A4F494E45524101;

    public const DENY_CODE = 'serial_apply_busy';

    public function maxInFlight(): int
    {
        return max(1, (int) config('joinera.apply.max_in_flight', 1));
    }

    public function deferSeconds(): int
    {
        return max(15, (int) config('joinera.apply.in_flight_defer_seconds', 60));
    }

    /**
     * Distinct application ids currently occupying an in-flight slot.
     */
    public function countInFlight(?int $exceptApplicationId = null): int
    {
        return $this->inFlightApplicationIdsCollection($exceptApplicationId)->count();
    }

    /**
     * @return list<int>
     */
    public function inFlightApplicationIds(?int $exceptApplicationId = null): array
    {
        return $this->inFlightApplicationIdsCollection($exceptApplicationId)->values()->all();
    }

    public function holdsSlot(int $applicationId): bool
    {
        $statusInFlight = Application::query()
            ->whereKey($applicationId)
            ->whereIn('status', [ApplicationStatus::PreparingDocs, ApplicationStatus::Applying])
            ->exists();

        if ($statusInFlight) {
            return true;
        }

        return ApplyAttempt::query()
            ->where('application_id', $applicationId)
            ->whereNull('kind')
            ->exists();
    }

    /**
     * True when this application already holds a slot, or a free slot exists.
     */
    public function tryAcquire(int $applicationId): bool
    {
        return (bool) $this->withGateLock(function () use ($applicationId): bool {
            if ($this->holdsSlot($applicationId)) {
                return true;
            }

            return $this->countInFlight() < $this->maxInFlight();
        });
    }

    /**
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    public function withGateLock(callable $callback): mixed
    {
        return DB::transaction(function () use ($callback) {
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(?)', [self::ADVISORY_LOCK_KEY]);
            }

            return $callback();
        });
    }

    /**
     * @return \Illuminate\Support\Collection<int, int>
     */
    private function inFlightApplicationIdsCollection(?int $exceptApplicationId = null)
    {
        $statusIds = Application::query()
            ->whereIn('status', [ApplicationStatus::PreparingDocs, ApplicationStatus::Applying])
            ->when(
                $exceptApplicationId !== null,
                fn ($q) => $q->where('id', '!=', $exceptApplicationId),
            )
            ->pluck('id');

        $openClaimIds = ApplyAttempt::query()
            ->whereNull('kind')
            ->when(
                $exceptApplicationId !== null,
                fn ($q) => $q->where('application_id', '!=', $exceptApplicationId),
            )
            ->pluck('application_id');

        return $statusIds->merge($openClaimIds)->unique()->map(fn ($id) => (int) $id);
    }
}
