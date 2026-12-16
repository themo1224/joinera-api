<?php

namespace App\Services\Apply;

use App\Models\ApplyStaffSession;
use Illuminate\Support\Facades\DB;

/**
 * Worker notifies Laravel when a parked live session is released (capacity / expire / gone).
 */
class ReleaseApplyStaffSessionFromWorker
{
    public const REASON_CAPACITY = 'capacity';

    public const REASON_EXPIRED = 'expired';

    public const REASON_WORKER_GONE = 'worker_gone';

    public const REASON_ABANDONED = 'abandoned';

    /**
     * @return array{ok: true, session: ApplyStaffSession|null}|array{ok: false, code: string}
     */
    public function handle(string $workerSessionId, string $reason): array
    {
        $normalized = $this->normalizeReason($reason);
        if ($normalized === null) {
            return ['ok' => false, 'code' => 'invalid_reason'];
        }

        return DB::transaction(function () use ($workerSessionId, $normalized): array {
            /** @var ApplyStaffSession|null $session */
            $session = ApplyStaffSession::query()
                ->where('worker_session_id', $workerSessionId)
                ->lockForUpdate()
                ->first();

            if ($session === null) {
                return ['ok' => true, 'session' => null];
            }

            if (! $session->isOpen()) {
                if ($session->release_reason === null || $session->release_reason === '') {
                    $session->release_reason = $normalized;
                    $session->save();
                }

                return ['ok' => true, 'session' => $session->fresh()];
            }

            if ($normalized === self::REASON_EXPIRED) {
                $session->status = ApplyStaffSession::STATUS_EXPIRED;
            } else {
                $session->status = ApplyStaffSession::STATUS_ABANDONED;
                $session->abandoned_at = now();
            }
            $session->release_reason = $normalized;
            $session->save();

            return ['ok' => true, 'session' => $session->fresh()];
        });
    }

    private function normalizeReason(string $reason): ?string
    {
        $raw = strtolower(trim($reason));

        return match ($raw) {
            self::REASON_CAPACITY,
            self::REASON_EXPIRED,
            self::REASON_WORKER_GONE,
            self::REASON_ABANDONED => $raw,
            default => null,
        };
    }
}
