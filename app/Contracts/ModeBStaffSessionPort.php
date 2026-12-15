<?php

namespace App\Contracts;

use App\Services\Apply\ModeBBrowserResult;

/**
 * Parked Staff live-browser continue / abandon against the Mode B worker.
 */
interface ModeBStaffSessionPort
{
    public function continueStaffSession(
        string $workerSessionId,
        int $userId,
        string $siteId,
        int $applicationId,
    ): ModeBBrowserResult;

    public function abandonStaffSession(string $workerSessionId): bool;

    /**
     * Extend parked session TTL. Returns worker expires_at ISO-8601, or null on failure.
     */
    public function extendStaffSession(string $workerSessionId): ?string;
}
