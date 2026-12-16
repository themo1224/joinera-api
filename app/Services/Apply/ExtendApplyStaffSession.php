<?php

namespace App\Services\Apply;

use App\Contracts\ModeBStaffSessionPort;
use App\Models\ApplyStaffSession;
use App\Models\User;
use Carbon\Carbon;

/**
 * Staff Extend — bump parked live-browser TTL on Laravel + Mode B worker.
 */
class ExtendApplyStaffSession
{
    public function __construct(
        private readonly ModeBStaffSessionPort $staffSessionPort,
    ) {}

    /**
     * @return array{ok: true, session: ApplyStaffSession}|array{ok: false, code: string}
     */
    public function handle(ApplyStaffSession $session, User $actor): array
    {
        unset($actor);
        $session->loadMissing('application');

        if ($session->isExpiredClock() || $session->status === ApplyStaffSession::STATUS_EXPIRED) {
            $session->status = ApplyStaffSession::STATUS_EXPIRED;
            $session->save();

            return ['ok' => false, 'code' => 'expired'];
        }

        if (! in_array($session->status, [
            ApplyStaffSession::STATUS_WAITING_STAFF,
            ApplyStaffSession::STATUS_STAFF_CONNECTED,
        ], true)) {
            return ['ok' => false, 'code' => 'unavailable'];
        }

        $ttlMinutes = max(5, (int) config('joinera.mode_b.staff_park.ttl_minutes', 15));
        $expiresAt = Carbon::now()->addMinutes($ttlMinutes);

        $workerExpires = $this->staffSessionPort->extendStaffSession(
            (string) $session->worker_session_id,
        );
        // null = worker session gone (404/410/failed). Do not fake a live TTL.
        if ($workerExpires === null) {
            $this->staffSessionPort->abandonStaffSession((string) $session->worker_session_id);
            $session->status = ApplyStaffSession::STATUS_EXPIRED;
            $session->release_reason = ApplyStaffSession::RELEASE_WORKER_GONE;
            $session->save();

            return ['ok' => false, 'code' => 'expired'];
        }
        if ($workerExpires !== '') {
            try {
                $expiresAt = Carbon::parse($workerExpires);
            } catch (\Throwable) {
                // Keep Laravel TTL bump when worker ISO is unparseable.
            }
        }

        $session->expires_at = $expiresAt;
        $session->save();

        return ['ok' => true, 'session' => $session->fresh()];
    }
}
