<?php

namespace App\Services\Apply;

use App\Enums\ApplyAttemptKind;
use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Support\ScrubSecrets;
use Illuminate\Support\Str;

/**
 * Plan 42 — seed worker retries from the latest eligible prior attempt form_plan.
 * Cold-start for challenge / missing_info / login / 2FA / identity_mismatch.
 */
final class BuildModeBResumePayload
{
    private const DEFAULT_MAX_ANSWERS = 100;

    /**
     * @return array{
     *     mode: 'mid_flow'|'confirm_only',
     *     from_attempt_id: int,
     *     answers_all: list<array<string, mixed>>,
     *     last_step_url: string|null,
     *     last_step_index: int|null,
     *     wizard_signature: string|null,
     *     submit_clicked: bool,
     *     steps_summary: list<array{step?: mixed, action?: mixed, url?: mixed}>
     * }|null
     */
    public function forApplication(Application $application): ?array
    {
        /** @var ApplyAttempt|null $prior */
        $prior = ApplyAttempt::query()
            ->where('application_id', $application->id)
            ->whereNotNull('kind')
            ->orderByDesc('id')
            ->first();

        if ($prior === null || ! is_array($prior->form_plan) || $prior->form_plan === []) {
            return null;
        }

        if ($prior->kind === ApplyAttemptKind::Success) {
            return null;
        }

        $plan = ScrubSecrets::array($prior->form_plan) ?? [];
        $submitClicked = $this->detectSubmitClicked($plan);
        $stop = strtolower(trim((string) $prior->stop_reason));

        // Absenden claimed but the form never left → re-fill/resubmit (mid_flow/cold),
        // never burn a confirm_only poll on an obviously open form.
        $formStillOpenStop =
            $stop === 'form_still_open'
            || Str::startsWith($stop, 'form_still_open:')
            || $stop === 'form_validation'
            || Str::startsWith($stop, 'form_validation:');

        // One confirm_only pass after Absenden; if that pass already failed thank-you
        // detection, cold-start instead of looping confirm_only forever (false
        // submit_clicked / SPA never left the form).
        if ($submitClicked && ! $formStillOpenStop && $this->confirmOnlyAlreadyExhausted($plan, $stop)) {
            return null;
        }

        if ($submitClicked && ! $formStillOpenStop) {
            return $this->payload(
                mode: 'confirm_only',
                attempt: $prior,
                plan: $plan,
                submitClicked: true,
            );
        }

        if ($prior->kind !== ApplyAttemptKind::Retryable) {
            return null;
        }

        if ($this->isColdStartStopReason($stop)) {
            return null;
        }

        $answersAll = $this->capAnswers($plan['answers_all'] ?? null);
        if ($answersAll === []) {
            return null;
        }

        return $this->payload(
            mode: 'mid_flow',
            attempt: $prior,
            plan: $plan,
            submitClicked: false,
            answersAll: $answersAll,
        );
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  list<array<string, mixed>>  $answersAll
     * @return array{
     *     mode: 'mid_flow'|'confirm_only',
     *     from_attempt_id: int,
     *     answers_all: list<array<string, mixed>>,
     *     last_step_url: string|null,
     *     last_step_index: int|null,
     *     wizard_signature: string|null,
     *     submit_clicked: bool,
     *     steps_summary: list<array{step?: mixed, action?: mixed, url?: mixed}>
     * }
     */
    private function payload(
        string $mode,
        ApplyAttempt $attempt,
        array $plan,
        bool $submitClicked,
        array $answersAll = [],
    ): array {
        if ($answersAll === [] && $mode === 'confirm_only') {
            $answersAll = $this->capAnswers($plan['answers_all'] ?? null);
        }

        $last = $this->lastStepMeta($plan);

        return [
            'mode' => $mode,
            'from_attempt_id' => (int) $attempt->id,
            'answers_all' => $answersAll,
            'last_step_url' => $last['url'],
            'last_step_index' => $last['index'],
            'wizard_signature' => is_string($plan['wizard_signature'] ?? null)
                ? Str::limit((string) $plan['wizard_signature'], 200, '')
                : null,
            'submit_clicked' => $submitClicked,
            'steps_summary' => $this->stepsSummary($plan),
        ];
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function detectSubmitClicked(array $plan): bool
    {
        if (($plan['submit_clicked'] ?? false) === true) {
            return true;
        }

        $steps = $plan['steps'] ?? null;
        if (! is_array($steps)) {
            return false;
        }

        foreach ($steps as $step) {
            if (! is_array($step)) {
                continue;
            }
            $action = strtolower((string) ($step['action'] ?? ''));
            if ($action === '') {
                continue;
            }
            // Clicked Absenden / submit paths (not submit_failed).
            if (
                $action === 'final_submit'
                || $action === 'stuck_next_to_submit'
                || $action === 'stuck_ai_submit'
                || $action === 'stuck_ai_submit_unconfirmed'
                || $action === 'final_submit_after_next_miss'
                || $action === 'final_submit_trap_retry'
                || $action === 'final_submit_ai_last_chance'
                || $action === 'submit_ai_last_chance_unconfirmed'
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function confirmOnlyAlreadyExhausted(array $plan, string $stop): bool
    {
        // After one confirm_only poll, cold-start whether thank-you missed or the
        // page still looks like an open form (form_validation / same-URL SPA).
        $exhaustStops =
            $stop === 'confirmation_not_found'
            || Str::startsWith($stop, 'confirmation_not_found:')
            || $stop === 'confirmation_ambiguous'
            || Str::startsWith($stop, 'confirmation_ambiguous:')
            || $stop === 'form_still_open'
            || Str::startsWith($stop, 'form_still_open:')
            || $stop === 'form_validation'
            || Str::startsWith($stop, 'form_validation:');
        if (! $exhaustStops) {
            return false;
        }

        $resume = $plan['resume'] ?? null;
        if (! is_array($resume)) {
            return false;
        }

        return ($resume['mode'] ?? null) === 'confirm_only';
    }

    private function isColdStartStopReason(string $stop): bool
    {
        if ($stop === '') {
            return false;
        }

        if (Str::startsWith($stop, 'missing_info')) {
            return true;
        }

        // Solver retryable stays mid_flow-eligible (robot retries captcha in-session next attempt).
        if ($stop === 'captcha_solver_retryable' || Str::startsWith($stop, 'captcha_solver')) {
            return false;
        }

        foreach ([
            'two_factor',
            'login_wall',
            'cookie_wall',
            'identity_mismatch',
            'session_user_mismatch',
            'context_missing',
        ] as $code) {
            if ($stop === $code || Str::startsWith($stop, $code.':')) {
                return true;
            }
        }

        // Unsolved captcha challenge (Staff / pause) — cold start.
        if ($stop === 'captcha' || Str::startsWith($stop, 'captcha:')) {
            return true;
        }

        return false;
    }

    /**
     * @param  mixed  $answersAll
     * @return list<array<string, mixed>>
     */
    private function capAnswers(mixed $answersAll): array
    {
        if (! is_array($answersAll)) {
            return [];
        }

        $max = (int) (env('MODE_B_RESUME_MAX_ANSWERS') ?: self::DEFAULT_MAX_ANSWERS);
        if ($max < 1) {
            $max = self::DEFAULT_MAX_ANSWERS;
        }

        $out = [];
        foreach ($answersAll as $row) {
            if (! is_array($row)) {
                continue;
            }
            $status = $row['status'] ?? null;
            if ($status !== 'mapped' && $status !== 'consent') {
                continue;
            }
            $out[] = $row;
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array{url: string|null, index: int|null}
     */
    private function lastStepMeta(array $plan): array
    {
        $steps = $plan['steps'] ?? null;
        if (! is_array($steps) || $steps === []) {
            $pageUrl = is_array($plan['page'] ?? null) && is_string($plan['page']['url'] ?? null)
                ? (string) $plan['page']['url']
                : null;

            return ['url' => $pageUrl, 'index' => null];
        }

        $last = null;
        foreach ($steps as $step) {
            if (is_array($step)) {
                $last = $step;
            }
        }

        if ($last === null) {
            return ['url' => null, 'index' => null];
        }

        return [
            'url' => is_string($last['url'] ?? null) ? (string) $last['url'] : null,
            'index' => isset($last['step']) && is_numeric($last['step']) ? (int) $last['step'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return list<array{step?: mixed, action?: mixed, url?: mixed}>
     */
    private function stepsSummary(array $plan): array
    {
        $steps = $plan['steps'] ?? null;
        if (! is_array($steps)) {
            return [];
        }

        $out = [];
        foreach (array_slice($steps, -8) as $step) {
            if (! is_array($step)) {
                continue;
            }
            $out[] = [
                'step' => $step['step'] ?? null,
                'action' => $step['action'] ?? null,
                'url' => $step['url'] ?? null,
            ];
        }

        return $out;
    }
}
