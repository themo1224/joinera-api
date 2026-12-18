<?php

namespace App\Services\Apply;

use App\Models\ApplyStaffSession;
use App\Services\RecordStaffParkReleasedAlert;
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

    public function __construct(
        private readonly RecordStaffParkReleasedAlert $recordParkReleasedAlert,
    ) {}

    /**
     * @return array{ok: true, session: ApplyStaffSession|null}|array{ok: false, code: string}
     */
    public function handle(string $workerSessionId, string $reason): array
    {
        $normalized = $this->normalizeReason($reason);
        if ($normalized === null) {
            return ['ok' => false, 'code' => 'invalid_reason'];
        }

        $result = DB::transaction(function () use ($workerSessionId, $normalized): array {
            /** @var ApplyStaffSession|null $session */
            $session = ApplyStaffSession::query()
                ->where('worker_session_id', $workerSessionId)
                ->lockForUpdate()
                ->first();

            if ($session === null) {
                return ['ok' => true, 'session' => null, 'newly_released' => false];
            }

            if (! $session->isOpen()) {
                if ($session->release_reason === null || $session->release_reason === '') {
                    $session->release_reason = $normalized;
                    $session->save();
                }

                return [
                    'ok' => true,
                    'session' => $session->fresh(),
                    'newly_released' => false,
                ];
            }

            if ($normalized === self::REASON_EXPIRED) {
                $session->status = ApplyStaffSession::STATUS_EXPIRED;
            } else {
                $session->status = ApplyStaffSession::STATUS_ABANDONED;
                $session->abandoned_at = now();
            }
            $session->release_reason = $normalized;
            $session->save();

            return [
                'ok' => true,
                'session' => $session->fresh(),
                'newly_released' => true,
            ];
        });

        if (
            ($result['newly_released'] ?? false) === true
            && $result['session'] instanceof ApplyStaffSession
        ) {
            $this->recordParkReleasedAlert->handle($result['session'], $normalized);
        }

        return [
            'ok' => true,
            'session' => $result['session'] ?? null,
        ];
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
