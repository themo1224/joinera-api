<?php

namespace App\Services\Apply;

use App\Contracts\ModeBStaffSessionPort;
use App\Models\ApplyAttempt;
use App\Models\ApplyStaffSession;
use App\Models\BlockEvent;
use App\Models\Application;
use Illuminate\Support\Carbon;

/**
 * Persist a parked worker live-view session when Mode B returns a residual challenge.
 */
class CreateApplyStaffSessionFromChallenge
{
    public function __construct(
        private readonly ModeBStaffSessionPort $staffSessionPort,
    ) {}

    public function handle(
        Application $application,
        ApplyAttempt $attempt,
        BlockEvent $block,
        ModeBBrowserResult $result,
    ): ?ApplyStaffSession {
        $kind = $this->residualKind($result);
        if ($kind === null) {
            return null;
        }

        $workerSessionId = $this->stringField($result->staffSessionId)
            ?? $this->blockString($result->formPlan, 'staff_session_id');
        $liveViewUrl = $this->stringField($result->liveViewUrl)
            ?? $this->blockString($result->formPlan, 'live_view_url');
        if ($workerSessionId === null || $liveViewUrl === null) {
            return null;
        }

        $expiresAt = $this->parseExpires($result->expiresAt)
            ?? $this->parseExpires($this->blockString($result->formPlan, 'expires_at'))
            ?? now()->addMinutes((int) config('joinera.mode_b.staff_park.ttl_minutes', 15));

        $pageUrl = $this->blockString($result->formPlan, 'page_url');

        // Close any prior open sessions for this application (DB + parked browser).
        $priors = ApplyStaffSession::query()
            ->where('application_id', $application->id)
            ->whereIn('status', [
                ApplyStaffSession::STATUS_WAITING_STAFF,
                ApplyStaffSession::STATUS_STAFF_CONNECTED,
                ApplyStaffSession::STATUS_RESUMING,
            ])
            ->get();
        foreach ($priors as $prior) {
            $this->staffSessionPort->abandonStaffSession((string) $prior->worker_session_id);
            $prior->status = ApplyStaffSession::STATUS_ABANDONED;
            $prior->abandoned_at = now();
            $prior->save();
        }

        return ApplyStaffSession::query()->create([
            'worker_session_id' => $workerSessionId,
            'application_id' => $application->id,
            'block_event_id' => $block->id,
            'apply_attempt_id' => $attempt->id,
            'kind' => $kind,
            'status' => ApplyStaffSession::STATUS_WAITING_STAFF,
            'live_view_url' => $liveViewUrl,
            'page_url' => $pageUrl,
            'expires_at' => $expiresAt,
        ]);
    }

    private function residualKind(ModeBBrowserResult $result): ?string
    {
        $detail = strtolower(trim((string) ($result->detail ?? '')));
        foreach (ApplyStaffSession::RESIDUAL_KINDS as $kind) {
            if ($detail === $kind || str_contains($detail, $kind)) {
                return $kind;
            }
        }
        $blockKind = $this->blockString($result->formPlan, 'kind');
        if (is_string($blockKind) && in_array($blockKind, ApplyStaffSession::RESIDUAL_KINDS, true)) {
            return $blockKind;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $formPlan
     */
    private function blockString(?array $formPlan, string $key): ?string
    {
        $block = is_array($formPlan['block'] ?? null) ? $formPlan['block'] : null;
        if (! is_array($block)) {
            return null;
        }
        $value = $block[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function stringField(?string $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function parseExpires(?string $raw): ?Carbon
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        try {
            return Carbon::parse($raw);
        } catch (\Throwable) {
            return null;
        }
    }
}
