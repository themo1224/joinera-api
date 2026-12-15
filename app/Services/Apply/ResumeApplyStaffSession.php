<?php

namespace App\Services\Apply;

use App\Contracts\ModeBStaffSessionPort;
use App\Enums\ApplicationStatus;
use App\Enums\ApplyAttemptKind;
use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Models\ApplyStaffSession;
use App\Models\SiteIdentity;
use App\Models\StaffAccessAudit;
use App\Models\User;
use App\Services\ResolveOpenBlockEvents;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Staff clicked Resume AI — continue the parked Playwright session.
 */
class ResumeApplyStaffSession
{
    public function __construct(
        private readonly ModeBStaffSessionPort $staffSessionPort,
        private readonly RunModeBSubmitAfterDocsReady $applyOutcome,
        private readonly ResolveOpenBlockEvents $resolveOpenBlockEvents,
        private readonly TransitionApplicationOnApplyOutcome $transition = new TransitionApplicationOnApplyOutcome,
    ) {}

    /**
     * @return array{ok: true, application: Application}|array{ok: false, code: string}
     */
    public function handle(ApplyStaffSession $session, User $actor): array
    {
        $session->loadMissing('application');
        $application = $session->application;
        if ($application === null) {
            return ['ok' => false, 'code' => 'not_found'];
        }

        $prepared = DB::transaction(function () use ($session, $actor, $application): array {
            /** @var ApplyStaffSession|null $locked */
            $locked = ApplyStaffSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->first();
            if ($locked === null) {
                return ['ok' => false, 'code' => 'not_found'];
            }

            if ($locked->isExpiredClock() || $locked->status === ApplyStaffSession::STATUS_EXPIRED) {
                $this->staffSessionPort->abandonStaffSession((string) $locked->worker_session_id);
                $locked->status = ApplyStaffSession::STATUS_EXPIRED;
                $locked->save();

                return ['ok' => false, 'code' => 'expired'];
            }

            if (! in_array($locked->status, [
                ApplyStaffSession::STATUS_WAITING_STAFF,
                ApplyStaffSession::STATUS_STAFF_CONNECTED,
            ], true)) {
                return ['ok' => false, 'code' => 'unavailable'];
            }

            $application->refresh();
            if ($application->status === ApplicationStatus::Submitted) {
                return ['ok' => false, 'code' => 'application_already_submitted'];
            }

            $openAttempt = ApplyAttempt::query()
                ->where('application_id', $application->id)
                ->whereNull('kind')
                ->lockForUpdate()
                ->exists();
            if ($openAttempt) {
                return ['ok' => false, 'code' => 'apply_in_progress'];
            }

            $ttlMinutes = max(5, (int) config('joinera.mode_b.staff_park.ttl_minutes', 15));
            $locked->status = ApplyStaffSession::STATUS_RESUMING;
            $locked->claimed_by = $actor->id;
            $locked->claimed_at = $locked->claimed_at ?? now();
            $locked->resumed_at = now();
            // Keep expiry sweep from reclaiming the browser mid-continue.
            $locked->expires_at = now()->addMinutes($ttlMinutes);
            $locked->save();

            return ['ok' => true, 'session' => $locked];
        });

        if (($prepared['ok'] ?? false) !== true) {
            return ['ok' => false, 'code' => (string) ($prepared['code'] ?? 'unavailable')];
        }

        /** @var ApplyStaffSession $locked */
        $locked = $prepared['session'];

        $this->audit($locked, $actor, 'staff_resume:'.$locked->kind);

        DB::transaction(function () use ($application): void {
            $this->resolveOpenBlockEvents->forApplication((int) $application->id);
            SiteIdentity::query()
                ->where('user_id', $application->user_id)
                ->where('site', $application->site)
                ->where('paused', true)
                ->update(['paused' => false]);
        });

        $this->transition->resumeForRetry($application);

        $attempt = ApplyAttempt::query()->create([
            'application_id' => $application->id,
            'kind' => null,
        ]);

        try {
            $result = $this->staffSessionPort->continueStaffSession(
                (string) $locked->worker_session_id,
                (int) $application->user_id,
                (string) $application->site,
                (int) $application->id,
            );
        } catch (Throwable) {
            $attempt->kind = ApplyAttemptKind::Retryable;
            $attempt->stop_reason = 'staff_session_continue_failed';
            $attempt->save();

            $locked->status = ApplyStaffSession::STATUS_WAITING_STAFF;
            $locked->save();

            return ['ok' => false, 'code' => 'worker_unavailable'];
        }

        $this->applyOutcome->applyResult($application->fresh(), $attempt->fresh(), $result);

        $locked->status = ApplyStaffSession::STATUS_COMPLETED;
        $locked->save();

        return ['ok' => true, 'application' => $application->fresh()];
    }

    private function audit(ApplyStaffSession $session, User $actor, string $reason): void
    {
        $application = $session->application;
        if ($application === null) {
            return;
        }
        $identity = SiteIdentity::query()
            ->where('user_id', $application->user_id)
            ->where('site', $application->site)
            ->first();
        if ($identity === null) {
            return;
        }
        StaffAccessAudit::query()->create([
            'actor_id' => $actor->id,
            'user_id' => $application->user_id,
            'site' => (string) $application->site,
            'site_identity_id' => $identity->id,
            'application_id' => $session->application_id,
            'reason' => $reason,
        ]);
    }
}
