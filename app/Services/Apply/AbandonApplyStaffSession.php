<?php

namespace App\Services\Apply;

use App\Contracts\ModeBStaffSessionPort;
use App\Models\ApplyStaffSession;
use App\Models\SiteIdentity;
use App\Models\StaffAccessAudit;
use App\Models\User;

class AbandonApplyStaffSession
{
    public function __construct(
        private readonly ModeBStaffSessionPort $staffSessionPort,
    ) {}

    /**
     * @return array{ok: true, session: ApplyStaffSession}|array{ok: false, code: string}
     */
    public function handle(ApplyStaffSession $session, User $actor): array
    {
        $session->loadMissing('application');

        if (! $session->isOpen() && $session->status !== ApplyStaffSession::STATUS_EXPIRED) {
            return ['ok' => false, 'code' => 'unavailable'];
        }

        $this->staffSessionPort->abandonStaffSession((string) $session->worker_session_id);

        $session->status = ApplyStaffSession::STATUS_ABANDONED;
        $session->abandoned_at = now();
        $session->release_reason = ApplyStaffSession::RELEASE_ABANDONED;
        $session->claimed_by = $actor->id;
        $session->save();

        $application = $session->application;
        if ($application !== null) {
            $identity = SiteIdentity::query()
                ->where('user_id', $application->user_id)
                ->where('site', $application->site)
                ->first();
            if ($identity !== null) {
                StaffAccessAudit::query()->create([
                    'actor_id' => $actor->id,
                    'user_id' => $application->user_id,
                    'site' => (string) $application->site,
                    'site_identity_id' => $identity->id,
                    'application_id' => $session->application_id,
                    'reason' => 'staff_abandon:'.$session->kind,
                ]);
            }
        }

        return ['ok' => true, 'session' => $session->fresh()];
    }
}
