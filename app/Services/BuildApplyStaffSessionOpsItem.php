<?php

namespace App\Services;

use App\Models\ApplyStaffSession;

class BuildApplyStaffSessionOpsItem
{
    /**
     * @return array{
     *     id: int,
     *     workerSessionId: string,
     *     applicationId: int,
     *     blockEventId: int|null,
     *     kind: string,
     *     status: string,
     *     liveViewUrl: string,
     *     pageUrl: string|null,
     *     expiresAt: string|null,
     *     claimedAt: string|null,
     *     releaseReason: string|null,
     *     instructionKey: string
     * }
     */
    public function handle(ApplyStaffSession $session): array
    {
        // Read path only — do not persist expiry here (would leak parked browsers).
        $status = (string) $session->status;
        if ($session->isOpen() && $session->isExpiredClock()) {
            $status = ApplyStaffSession::STATUS_EXPIRED;
        }
        if ($status === ApplyStaffSession::STATUS_EXPIRED) {
            $uiStatus = 'expired';
        } elseif ($status === ApplyStaffSession::STATUS_RESUMING) {
            $uiStatus = 'resuming';
        } elseif ($status === ApplyStaffSession::STATUS_STAFF_CONNECTED) {
            $uiStatus = 'staff_connected';
        } elseif ($status === ApplyStaffSession::STATUS_WAITING_STAFF) {
            $uiStatus = 'waiting_staff';
        } elseif (in_array($status, [ApplyStaffSession::STATUS_ABANDONED, ApplyStaffSession::STATUS_COMPLETED], true)) {
            $uiStatus = 'unavailable';
        } else {
            $uiStatus = 'unavailable';
        }

        $releaseReason = is_string($session->release_reason) && $session->release_reason !== ''
            ? (string) $session->release_reason
            : null;

        return [
            'id' => $session->id,
            'workerSessionId' => (string) $session->worker_session_id,
            'applicationId' => (int) $session->application_id,
            'blockEventId' => $session->block_event_id,
            'kind' => (string) $session->kind,
            'status' => $uiStatus,
            'liveViewUrl' => (string) $session->live_view_url,
            'pageUrl' => is_string($session->page_url) && $session->page_url !== ''
                ? $session->page_url
                : null,
            'expiresAt' => $session->expires_at?->toISOString(),
            'claimedAt' => $session->claimed_at?->toISOString(),
            'releaseReason' => $releaseReason,
            'instructionKey' => match ((string) $session->kind) {
                'login_wall' => 'login_wall',
                'two_factor' => 'two_factor',
                'missing_info' => 'missing_info',
                default => 'captcha',
            },
        ];
    }
}
