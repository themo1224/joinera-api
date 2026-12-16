<?php

namespace App\Services\Apply;

use App\Contracts\ModeBBrowserPort;
use App\Contracts\ModeBSubmitAfterDocsReady;
use App\Enums\ApplicationStatus;
use App\Enums\ApplyAttemptKind;
use App\Enums\ModeBBrowserOutcome;
use App\Events\ApplicationStatusChanged;
use App\Exceptions\ModeBRetryableException;
use App\Jobs\RecordApplyChallengeAlert;
use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Models\BlockEvent;
use App\Models\SiteIdentity;
use App\Services\Docs\SnapshotApplicationDocsForSend;
use App\Support\ScrubSecrets;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mode B submit after docs gate: call browser port, then persist outcome.
 */
class RunModeBSubmitAfterDocsReady implements ModeBSubmitAfterDocsReady
{
    public function __construct(
        private readonly ModeBBrowserPort $browser,
        private readonly SnapshotApplicationDocsForSend $snapshotDocs,
        // Must be container-injected (needs ModeBStaffSessionPort). Never default-construct.
        private readonly CreateApplyStaffSessionFromChallenge $createStaffSession,
        private readonly TransitionApplicationOnApplyOutcome $transition = new TransitionApplicationOnApplyOutcome,
        private readonly ApplyRetryCircuitBreaker $circuitBreaker = new ApplyRetryCircuitBreaker,
        private readonly UpgradeListingApplyUrlFromHandoff $upgradeHandoffUrl = new UpgradeListingApplyUrlFromHandoff,
    ) {}

    public function handle(Application $application, ApplyAttempt $attempt): void
    {
        $application->refresh();

        if ($application->status === ApplicationStatus::Submitted) {
            return;
        }

        $result = $this->browser->submit(
            (int) $application->user_id,
            (string) $application->site,
            (int) $application->id,
        );

        $this->applyResult($application, $attempt, $result);
    }

    /**
     * Persist a worker outcome (submit or Staff live-session continue).
     */
    public function applyResult(
        Application $application,
        ApplyAttempt $attempt,
        ModeBBrowserResult $result,
    ): void {
        match ($result->outcome) {
            ModeBBrowserOutcome::Success => $this->markSubmitted($application, $attempt, $result),
            ModeBBrowserOutcome::IdentityMismatch => $this->markIdentityMismatch($application, $attempt, $result),
            ModeBBrowserOutcome::Challenge => $this->markChallenge($application, $attempt, $result),
            ModeBBrowserOutcome::Retryable => $this->markRetryable($attempt, $result, $application),
        };
    }

    private function markSubmitted(
        Application $application,
        ApplyAttempt $attempt,
        ModeBBrowserResult $result,
    ): void {
        DB::transaction(function () use ($application, $attempt, $result): void {
            /** @var Application $locked */
            $locked = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ApplicationStatus::Applying) {
                return;
            }

            $from = $locked->status->value;
            $locked->status = ApplicationStatus::Submitted;
            $locked->save();

            ApplicationStatusChanged::dispatch(
                $locked->id,
                $from,
                ApplicationStatus::Submitted->value,
            );

            $attempt->kind = ApplyAttemptKind::Success;
            $attempt->confirmation_reference = $result->confirmationReference;
            $attempt->stop_reason = null;
            // Plan 16 — keep form_plan on success for Staff replay/debug.
            if (is_array($result->formPlan)) {
                $attempt->form_plan = ScrubSecrets::array($result->formPlan);
            }
            $attempt->save();

            $this->maybeUpgradeListingApplyUrl($application, $result->formPlan);

            $application->refresh();
        });

        // Freeze CV/cover for Staff sent-history; never block submit on snapshot failure.
        $application->refresh();
        $attempt->refresh();
        if ($application->status === ApplicationStatus::Submitted) {
            $this->snapshotDocs->handle($application, $attempt);
        }
    }

    private function markIdentityMismatch(
        Application $application,
        ApplyAttempt $attempt,
        ModeBBrowserResult $result,
    ): void {
        $attempt->kind = ApplyAttemptKind::HardFail;
        // Preserve worker detail (e.g. external_apply:https://...) so Staff sees the company link.
        $detail = trim((string) ($result->detail ?? ''));
        $attempt->stop_reason = $detail !== ''
            ? mb_substr($detail, 0, 255)
            : ModeBBrowserOutcome::IdentityMismatch->value;
        $attempt->confirmation_reference = null;
        // Plan 10 — persist form plan for replay/debug (even when missing_info).
        if (is_array($result->formPlan)) {
            $attempt->form_plan = ScrubSecrets::array($result->formPlan);
        }
        $attempt->save();

        $this->maybeUpgradeListingApplyUrl($application, $result->formPlan);

        // Milestone 2 — auto-pause queue item until Staff fills candidate profile (no SiteIdentity pause).
        if (str_starts_with(strtolower((string) $attempt->stop_reason), 'missing_info:')) {
            $this->openMissingInfoBlock($application);
        }

        $this->transition->pause($application);
    }

    /**
     * Open one missing_info BlockEvent per application (idempotent while unresolved).
     */
    private function openMissingInfoBlock(Application $application): void
    {
        $exists = BlockEvent::query()
            ->where('application_id', $application->id)
            ->where('observed_kind', BlockEvent::KIND_MISSING_INFO)
            ->whereNull('resolved_at')
            ->exists();

        if ($exists) {
            return;
        }

        BlockEvent::query()->create([
            'user_id' => $application->user_id,
            'site' => $application->site,
            'application_id' => $application->id,
            'observed_kind' => BlockEvent::KIND_MISSING_INFO,
            'resolved_at' => null,
        ]);
    }

    private function markChallenge(
        Application $application,
        ApplyAttempt $attempt,
        ModeBBrowserResult $result,
    ): void {
        $observed = $this->normalizeObservedKind($result->detail);

        $blockEventId = null;
        /** @var BlockEvent|null $blockModel */
        $blockModel = null;

        DB::transaction(function () use ($application, $attempt, $observed, $result, &$blockEventId, &$blockModel): void {
            $attempt->kind = ApplyAttemptKind::Challenge;
            $attempt->stop_reason = $observed;
            $attempt->confirmation_reference = null;
            // Plan 25/28 — keep scrubbed form_plan (incl. block audit) for Staff pause triage.
            if (is_array($result->formPlan)) {
                $attempt->form_plan = ScrubSecrets::array($result->formPlan);
            }
            $attempt->save();

            $this->maybeUpgradeListingApplyUrl($application, $result->formPlan);

            // Plan 25 — open pause = resolved_at null (works without board SiteIdentity).
            $block = BlockEvent::query()->create([
                'user_id' => $application->user_id,
                'site' => $application->site,
                'application_id' => $application->id,
                'observed_kind' => $observed,
                'resolved_at' => null,
            ]);
            $blockEventId = $block->id;
            $blockModel = $block;

            // Legacy board path: also pause SiteIdentity when present.
            SiteIdentity::query()
                ->where('user_id', $application->user_id)
                ->where('site', $application->site)
                ->where('paused', false)
                ->update(['paused' => true]);
        });

        if ($blockModel instanceof BlockEvent) {
            $this->createStaffSession->handle($application, $attempt, $blockModel, $result);
        }

        $this->transition->pause($application);

        RecordApplyChallengeAlert::dispatch(
            (int) $application->user_id,
            (string) $application->site,
            (int) $application->id,
            $observed,
            $blockEventId,
        );
    }

    private function markRetryable(
        ApplyAttempt $attempt,
        ModeBBrowserResult $result,
        Application $application,
    ): void {
        // Captcha / solver-not-configured is Staff-visible pause, not a soft retry loop.
        if (TransitionApplicationOnApplyOutcome::isCaptchaPauseReason($result->detail)) {
            $this->markChallenge($application, $attempt, $result);

            return;
        }

        $detail = (string) ($result->detail ?? 'mode_b_retryable');

        // Metric #8 — N consecutive same stop_reason → challenge + BlockEvent (no endless applying).
        if ($this->circuitBreaker->shouldTrip((int) $application->id, $detail, includeCurrent: false)) {
            $this->circuitBreaker->escalateToChallenge(
                $application,
                $attempt,
                $detail,
                is_array($result->formPlan) ? $result->formPlan : null,
            );

            return;
        }

        $attempt->kind = ApplyAttemptKind::Retryable;
        $attempt->stop_reason = $result->detail;
        $attempt->confirmation_reference = null;
        // Plan 28/29 — soft failure audit only; challenge/hard paths do not throw (no infinite loop).
        if (is_array($result->formPlan)) {
            $attempt->form_plan = ScrubSecrets::array($result->formPlan);
        }
        $attempt->save();

        $this->maybeUpgradeListingApplyUrl($application, $result->formPlan);

        throw new ModeBRetryableException($detail);
    }

    /**
     * Phase 3 — never throw from handoff upgrade; fail-closed preference rules apply.
     *
     * @param  array<string, mixed>|null  $formPlan
     */
    private function maybeUpgradeListingApplyUrl(Application $application, ?array $formPlan): void
    {
        try {
            $this->upgradeHandoffUrl->handle($application, $formPlan);
        } catch (\Throwable) {
            // Listing upgrade must not break apply outcome persistence.
        }
    }

    /**
     * Plan 45 — map worker challenge detail to BlockEvent kind without defaulting every unknown to captcha.
     */
    private function normalizeObservedKind(?string $detail): string
    {
        $raw = strtolower(trim((string) $detail));

        if ($raw === '') {
            return BlockEvent::KIND_CAPTCHA;
        }

        if (in_array($raw, [BlockEvent::KIND_TWO_FACTOR, '2fa', 'two-factor'], true)) {
            return BlockEvent::KIND_TWO_FACTOR;
        }

        if (in_array($raw, [
            BlockEvent::KIND_LOGIN_WALL,
            'login',
            'soft_signup_failed',
            'missing_apply_email',
            'not_simple_signup',
        ], true)) {
            return BlockEvent::KIND_LOGIN_WALL;
        }

        if (in_array($raw, [BlockEvent::KIND_COOKIE_WALL, 'cookie', 'cookie-wall'], true)) {
            return BlockEvent::KIND_COOKIE_WALL;
        }

        if (in_array($raw, [BlockEvent::KIND_SITE_BLOCKER, 'site-blocker', 'blocker'], true)) {
            return BlockEvent::KIND_SITE_BLOCKER;
        }

        // Agent gave up — Staff live Take over (parked as site_blocker).
        if (in_array($raw, [
            'agent_stuck',
            'agent_stop_hard',
            'agent_budget_exhausted',
            'hard_fail',
        ], true)) {
            return BlockEvent::KIND_SITE_BLOCKER;
        }

        // Opaque company-form gaps park as missing_info (Staff live Take over).
        if ($raw === BlockEvent::KIND_MISSING_INFO || str_starts_with($raw, 'missing_info')) {
            return BlockEvent::KIND_MISSING_INFO;
        }

        if (
            $raw === BlockEvent::KIND_CAPTCHA
            || str_starts_with($raw, 'captcha')
            || str_contains($raw, 'recaptcha')
            || str_contains($raw, 'hcaptcha')
            || str_contains($raw, 'turnstile')
            || str_contains($raw, 'friendlycaptcha')
            || str_contains($raw, 'frc_')
            || str_contains($raw, 'anti_robot')
            || str_contains($raw, 'hard_captcha')
        ) {
            return BlockEvent::KIND_CAPTCHA;
        }

        if (
            str_contains($raw, 'login')
            || str_contains($raw, 'signup')
            || str_contains($raw, 'signin')
            || str_contains($raw, 'auth')
            || str_contains($raw, 'anmelden')
        ) {
            return BlockEvent::KIND_LOGIN_WALL;
        }

        $slug = preg_replace('/[^a-z0-9_]+/', '_', $raw) ?: 'unknown_challenge';

        return Str::limit($slug, 64, '');
    }
}
