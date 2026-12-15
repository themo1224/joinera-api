<?php

namespace App\Services\Apply;

use App\Contracts\ModeBBrowserPort;
use App\Contracts\ModeBStaffSessionPort;
use App\Enums\DocArtifactKind;
use App\Models\Application;
use App\Models\DocArtifact;

/**
 * Fixture stand-in for an external Playwright browser worker.
 * Resolves DocArtifact paths internally; never accepts another user's session id.
 */
class FixtureModeBBrowserAdapter implements ModeBBrowserPort, ModeBStaffSessionPort
{
    public function submit(int $userId, string $siteId, int $applicationId): ModeBBrowserResult
    {
        $application = Application::query()->find($applicationId);
        if ($application === null) {
            return ModeBBrowserResult::identityMismatch('application_missing');
        }

        if ((int) $application->user_id !== $userId || (string) $application->site !== $siteId) {
            return ModeBBrowserResult::identityMismatch('session_user_mismatch');
        }

        // Stub: warm/login session for this user×site only.
        // Stub: open listing for application_id.
        if (! $this->hasBothArtifacts($applicationId)) {
            return ModeBBrowserResult::identityMismatch('missing_artifacts');
        }

        // Stub: upload cv + cover DocArtifact PDFs, submit form, parse confirmation.
        return ModeBBrowserResult::success('fixture-'.$applicationId);
    }

    public function continueStaffSession(
        string $workerSessionId,
        int $userId,
        string $siteId,
        int $applicationId,
    ): ModeBBrowserResult {
        return ModeBBrowserResult::success('fixture-staff-resume-'.$applicationId);
    }

    public function abandonStaffSession(string $workerSessionId): bool
    {
        return true;
    }

    public function extendStaffSession(string $workerSessionId): ?string
    {
        $ttlMinutes = max(5, (int) config('joinera.mode_b.staff_park.ttl_minutes', 15));

        return now()->addMinutes($ttlMinutes)->toIso8601String();
    }

    private function hasBothArtifacts(int $applicationId): bool
    {
        $kinds = DocArtifact::query()
            ->where('application_id', $applicationId)
            ->pluck('kind')
            ->map(fn ($kind) => $kind instanceof DocArtifactKind ? $kind->value : (string) $kind)
            ->all();

        return in_array(DocArtifactKind::Cv->value, $kinds, true)
            && in_array(DocArtifactKind::Cover->value, $kinds, true);
    }
}
