<?php

namespace App\Services\Apply;

use App\Contracts\ModeBStaffSessionPort;
use App\Models\ApplyStaffSession;

class ExpireApplyStaffSessions
{
    public function __construct(
        private readonly ModeBStaffSessionPort $staffSessionPort,
    ) {}

    public function handle(): int
    {
        $expired = ApplyStaffSession::query()
            ->whereIn('status', [
                ApplyStaffSession::STATUS_WAITING_STAFF,
                ApplyStaffSession::STATUS_STAFF_CONNECTED,
                ApplyStaffSession::STATUS_RESUMING,
            ])
            ->where('expires_at', '<', now())
            ->get();

        $count = 0;
        foreach ($expired as $session) {
            $this->staffSessionPort->abandonStaffSession((string) $session->worker_session_id);
            $session->status = ApplyStaffSession::STATUS_EXPIRED;
            $session->release_reason = ApplyStaffSession::RELEASE_EXPIRED;
            $session->save();
            $count++;
        }

        return $count;
    }
}
