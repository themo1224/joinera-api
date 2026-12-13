<?php

namespace App\Services\Apply;

use App\Enums\ApplicationStatus;
use App\Events\ApplicationStatusChanged;
use App\Models\Application;
use Illuminate\Support\Facades\DB;

/**
 * Durable application status after a finalized Mode B / claim / docs outcome.
 * Never writes submitted — success and Staff manual-complete own that path.
 */
class TransitionApplicationOnApplyOutcome
{
    /**
     * Move applying → paused when Staff must act (challenge / hard_fail / captcha pause).
     * Idempotent if already paused; no-op if submitted or not applying/paused.
     */
    public function pause(Application $application): void
    {
        DB::transaction(function () use ($application): void {
            /** @var Application $locked */
            $locked = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === ApplicationStatus::Paused) {
                $application->refresh();

                return;
            }

            if ($locked->status !== ApplicationStatus::Applying) {
                return;
            }

            $from = $locked->status->value;
            $locked->status = ApplicationStatus::Paused;
            $locked->save();

            ApplicationStatusChanged::dispatch(
                $locked->id,
                $from,
                ApplicationStatus::Paused->value,
            );

            $application->refresh();
        });
    }

    /**
     * Staff retry: paused → applying so ClaimApplyingApplication can take the next attempt.
     */
    public function resumeForRetry(Application $application): void
    {
        DB::transaction(function () use ($application): void {
            /** @var Application $locked */
            $locked = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ApplicationStatus::Paused) {
                return;
            }

            $from = $locked->status->value;
            $locked->status = ApplicationStatus::Applying;
            $locked->save();

            ApplicationStatusChanged::dispatch(
                $locked->id,
                $from,
                ApplicationStatus::Applying->value,
            );

            $application->refresh();
        });
    }

    /**
     * Soft retryable stop_reasons that must become Staff-visible captcha pauses.
     */
    public static function isCaptchaPauseReason(?string $detail): bool
    {
        $raw = strtolower(trim((string) $detail));
        if ($raw === '') {
            return false;
        }

        if ($raw === 'captcha_solver_not_configured' || $raw === 'captcha') {
            return true;
        }

        return str_starts_with($raw, 'captcha')
            || str_contains($raw, 'recaptcha')
            || str_contains($raw, 'hcaptcha')
            || str_contains($raw, 'turnstile')
            || str_contains($raw, 'friendlycaptcha')
            || str_contains($raw, 'anti_robot')
            || str_contains($raw, 'hard_captcha');
    }
}
