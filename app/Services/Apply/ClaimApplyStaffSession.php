<?php

namespace App\Services\Apply;

use App\Contracts\ModeBStaffSessionPort;
use App\Models\ApplyStaffSession;
use App\Models\SiteIdentity;
use App\Models\StaffAccessAudit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

class ClaimApplyStaffSession
{
    public function __construct(
        private readonly ModeBStaffSessionPort $staffSessionPort,
        private readonly ReleaseApplyStaffSessionFromWorker $releaseFromWorker,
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
                $locked->release_reason = $locked->release_reason ?: ApplyStaffSession::RELEASE_EXPIRED;
                $locked->save();

                return ['ok' => false, 'code' => 'expired'];
            }

            if (! $locked->isOpen()) {
                return ['ok' => false, 'code' => 'unavailable'];
            }

            // Already claimed — idempotent success for the same open session.
            if ($locked->status === ApplyStaffSession::STATUS_STAFF_CONNECTED) {
                return ['ok' => true, 'session' => $locked];
            }

            if ($locked->status === ApplyStaffSession::STATUS_RESUMING) {
                return ['ok' => false, 'code' => 'unavailable'];
            }

            $workerAlive = $this->workerStillHoldsSession($locked);
            if ($workerAlive === false) {
                $this->releaseFromWorker->handle(
                    (string) $locked->worker_session_id,
                    ReleaseApplyStaffSessionFromWorker::REASON_WORKER_GONE,
                );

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

    /**
     * True = parked, false = explicitly gone, null = could not reach worker (allow claim).
     */
    private function workerStillHoldsSession(ApplyStaffSession $session): ?bool
    {
        $metaUrl = $this->metaUrl($session);
        if ($metaUrl === null) {
            return false;
        }

        try {
            $response = Http::timeout(5)
                ->acceptJson()
                ->get($metaUrl);
        } catch (Throwable) {
            return null;
        }

        if ($response->status() === 404) {
            return false;
        }

        if (! $response->successful()) {
            return null;
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            return null;
        }

        return ($payload['ok'] ?? false) === true;
    }

    private function metaUrl(ApplyStaffSession $session): ?string
    {
        $workerId = trim((string) $session->worker_session_id);
        $workerBase = rtrim((string) config('joinera.mode_b.worker_url', ''), '/');
        if ($workerBase !== '' && $workerId !== '') {
            return $workerBase.'/live/'.$workerId.'/meta';
        }

        $live = trim((string) $session->live_view_url);
        if ($live === '') {
            return null;
        }

        return rtrim($live, '/').'/meta';
    }
}
