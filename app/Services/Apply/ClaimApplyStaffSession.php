<?php

namespace App\Services\Apply;

use App\Contracts\ModeBStaffSessionPort;
use App\Models\ApplyStaffSession;
use App\Models\SiteIdentity;
use App\Models\StaffAccessAudit;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ClaimApplyStaffSession
{
    public function __construct(
        private readonly ModeBStaffSessionPort $staffSessionPort,
    ) {}

    /**
     * @return array{ok: true, session: ApplyStaffSession}|array{ok: false, code: string}
     */
    public function handle(ApplyStaffSession $session, User $actor): array
    {
        return DB::transaction(function () use ($session, $actor): array {
            /** @var ApplyStaffSession|null $locked */
            $locked = ApplyStaffSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->first();
            if ($locked === null) {
                return ['ok' => false, 'code' => 'not_found'];
            }

            $locked->loadMissing('application');

            if ($locked->isExpiredClock() || $locked->status === ApplyStaffSession::STATUS_EXPIRED) {
                $this->staffSessionPort->abandonStaffSession((string) $locked->worker_session_id);
                $locked->status = ApplyStaffSession::STATUS_EXPIRED;
                $locked->save();

                return ['ok' => false, 'code' => 'expired'];
            }

            if (! $locked->isOpen()) {
                return ['ok' => false, 'code' => 'unavailable'];
            }

            $locked->status = ApplyStaffSession::STATUS_STAFF_CONNECTED;
            $locked->claimed_by = $actor->id;
            $locked->claimed_at = now();
            $locked->save();

            $application = $locked->application;
            if ($application !== null) {
                $identity = SiteIdentity::query()
                    ->where('user_id', $application->user_id)
                    ->where('site', $application->site)
                    ->first();

                // staff_access_audits.site_identity_id is required — skip when company-site has none.
                if ($identity !== null) {
                    StaffAccessAudit::query()->create([
                        'actor_id' => $actor->id,
                        'user_id' => $application->user_id,
                        'site' => (string) $application->site,
                        'site_identity_id' => $identity->id,
                        'application_id' => $locked->application_id,
                        'reason' => 'staff_live_claim:'.$locked->kind,
                    ]);
                }
            }

            return ['ok' => true, 'session' => $locked->fresh()];
        });
    }
}
