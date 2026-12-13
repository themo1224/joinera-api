<?php

namespace App\Services\Apply;

use App\Enums\ApplyAttemptKind;
use App\Jobs\RecordApplyChallengeAlert;
use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Models\BlockEvent;
use App\Models\SiteIdentity;
use App\Support\ScrubSecrets;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Metric #8 — stop unbounded same-stopReason applying retries.
 * After N consecutive Retryable attempts with the same normalized reason, promote to Challenge.
 */
class ApplyRetryCircuitBreaker
{
    public const STOP_REASON_STALE_APPLYING = 'stale_applying';

    public function __construct(
        private readonly TransitionApplicationOnApplyOutcome $transition = new TransitionApplicationOnApplyOutcome,
    ) {}

    /** Phase 6 — scene/handoff misses should not burn the full retry budget. */
    public const SCENE_HANDOFF_CODES = [
        'entry_cta_miss',
        'ats_handoff_unadopted',
        'cross_origin_target_ignored',
    ];

    public function limit(): int
    {
        return max(1, (int) config('joinera.apply.same_stop_reason_limit', 3));
    }

    public function sceneHandoffLimit(): int
    {
        return max(1, (int) config('joinera.apply.scene_handoff_stop_reason_limit', 2));
    }

    public function staleApplyingSeconds(): int
    {
        return max(60, (int) config('joinera.apply.stale_applying_seconds', 1800));
    }

    public function normalizeStopReason(?string $stopReason): string
    {
        $raw = strtolower(trim((string) $stopReason));
        if ($raw === '') {
            return 'unknown';
        }

        if (str_contains($raw, ':')) {
            $base = explode(':', $raw, 2)[0];

            return $base !== '' ? $base : 'unknown';
        }

        return $raw;
    }

    public function isSceneHandoffStopReason(?string $stopReason): bool
    {
        return in_array($this->normalizeStopReason($stopReason), self::SCENE_HANDOFF_CODES, true);
    }

    /**
     * Effective trip limit for this stop reason (scene handoff codes use a lower cap).
     */
    public function limitForStopReason(?string $stopReason): int
    {
        return $this->isSceneHandoffStopReason($stopReason)
            ? $this->sceneHandoffLimit()
            : $this->limit();
    }

    /**
     * Count unbroken newest-first Retryable attempts with the same normalized stop reason.
     */
    public function consecutiveSameRetryableCount(int $applicationId, string $stopReason): int
    {
        $target = $this->normalizeStopReason($stopReason);
        $attempts = ApplyAttempt::query()
            ->where('application_id', $applicationId)
            ->orderByDesc('id')
            ->get(['id', 'kind', 'stop_reason']);

        $count = 0;
        foreach ($attempts as $attempt) {
            // Skip the in-flight open claim (kind null); it is not a finalized failure yet.
            if ($attempt->kind === null) {
                continue;
            }

            if ($attempt->kind !== ApplyAttemptKind::Retryable) {
                break;
            }

            if ($this->normalizeStopReason($attempt->stop_reason) !== $target) {
                break;
            }

            $count++;
        }

        return $count;
    }

    /**
     * Whether saving/recording one more failure with this stop reason should escalate.
     *
     * @param  bool  $includeCurrent  When true, prior consecutive count already includes the current attempt row.
     */
    public function shouldTrip(int $applicationId, string $stopReason, bool $includeCurrent = false): bool
    {
        $prior = $this->consecutiveSameRetryableCount($applicationId, $stopReason);
        $total = $includeCurrent ? $prior : $prior + 1;

        return $total >= $this->limitForStopReason($stopReason);
    }

    /**
     * Promote attempt to Challenge + open BlockEvent + pause application (Staff-visible).
     *
     * @param  array<string, mixed>|null  $formPlan
     */
    public function escalateToChallenge(
        Application $application,
        ApplyAttempt $attempt,
        string $stopReason,
        ?array $formPlan = null,
    ): void {
        $observed = $this->normalizeObservedKind($stopReason);

        $blockEventId = null;

        DB::transaction(function () use ($application, $attempt, $observed, $formPlan, &$blockEventId): void {
            $attempt->kind = ApplyAttemptKind::Challenge;
            $attempt->stop_reason = $observed;
            $attempt->confirmation_reference = null;
            if (is_array($formPlan)) {
                $attempt->form_plan = ScrubSecrets::array($formPlan);
            }
            $attempt->save();

            $block = BlockEvent::query()->create([
                'user_id' => $application->user_id,
                'site' => $application->site,
                'application_id' => $application->id,
                'observed_kind' => $observed,
                'resolved_at' => null,
            ]);
            $blockEventId = $block->id;

            SiteIdentity::query()
                ->where('user_id', $application->user_id)
                ->where('site', $application->site)
                ->where('paused', false)
                ->update(['paused' => true]);
        });

        $this->transition->pause($application);

        RecordApplyChallengeAlert::dispatch(
            (int) $application->user_id,
            (string) $application->site,
            (int) $application->id,
            $observed,
            $blockEventId,
        );
    }

    /**
     * Map stop/detail strings to BlockEvent observed_kind (same rules as Mode B challenge path).
     */
    public function normalizeObservedKind(?string $detail): string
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
