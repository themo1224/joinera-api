<?php

namespace App\Services;

use App\Models\AdminAlert;
use App\Models\ApplyStaffSession;
use App\Services\Apply\ReleaseApplyStaffSessionFromWorker;

/**
 * P0: notify Staff when a parked live Take over dies (capacity / worker_gone).
 * One alert per staff session id — duplicate releases are ignored.
 */
class RecordStaffParkReleasedAlert
{
    public function handle(ApplyStaffSession $session, string $reason): void
    {
        if (! in_array($reason, [
            ReleaseApplyStaffSessionFromWorker::REASON_CAPACITY,
            ReleaseApplyStaffSessionFromWorker::REASON_WORKER_GONE,
        ], true)) {
            return;
        }

        $sessionId = (int) $session->id;

        $already = AdminAlert::query()
            ->where('kind', AdminAlert::KIND_STAFF_PARK_RELEASED)
            ->where('payload->staff_session_id', $sessionId)
            ->exists();

        if ($already) {
            return;
        }

        $application = $session->relationLoaded('application')
            ? $session->application
            : $session->application()->with('user')->first();

        $applicantName = $application?->user?->name;
        $applicationId = (int) $session->application_id;
        $userId = $application !== null ? (int) $application->user_id : null;

        $who = $applicantName !== null && $applicantName !== ''
            ? $applicantName
            : ($userId !== null ? 'applicant #'.$userId : 'unknown applicant');

        $message = sprintf(
            'Live Take over ended (%s) for %s — application #%d. Park is no longer available.',
            $reason,
            $who,
            $applicationId,
        );

        AdminAlert::query()->create([
            'kind' => AdminAlert::KIND_STAFF_PARK_RELEASED,
            'site' => $application?->site,
            'payload' => [
                'message' => $message,
                'release_reason' => $reason,
                'staff_session_id' => $sessionId,
                'worker_session_id' => (string) $session->worker_session_id,
                'application_id' => $applicationId,
                'user_id' => $userId,
                'applicant_name' => $applicantName,
                'block_event_id' => $session->block_event_id !== null ? (int) $session->block_event_id : null,
                'kind' => (string) $session->kind,
            ],
        ]);
    }
}
