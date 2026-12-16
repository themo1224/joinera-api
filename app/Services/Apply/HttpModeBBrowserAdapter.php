<?php

namespace App\Services\Apply;

use App\Contracts\ModeBBrowserPort;
use App\Contracts\ModeBStaffSessionPort;
use App\Enums\ModeBBrowserOutcome;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Calls the external Playwright Mode B worker over HTTP.
 * Request body is user_id + site_id + application_id only.
 */
class HttpModeBBrowserAdapter implements ModeBBrowserPort, ModeBStaffSessionPort
{
    public function submit(int $userId, string $siteId, int $applicationId): ModeBBrowserResult
    {
        return $this->postJson('/submit', [
            'user_id' => $userId,
            'site_id' => $siteId,
            'application_id' => $applicationId,
        ], $applicationId);
    }

    public function continueStaffSession(
        string $workerSessionId,
        int $userId,
        string $siteId,
        int $applicationId,
    ): ModeBBrowserResult {
        return $this->postJson('/continue', [
            'session_id' => $workerSessionId,
            'staff_session_id' => $workerSessionId,
            'user_id' => $userId,
            'site_id' => $siteId,
            'application_id' => $applicationId,
            'staff_cleared' => true,
        ], $applicationId, continueTimeout: true);
    }

    public function abandonStaffSession(string $workerSessionId): bool
    {
        $base = (string) config('joinera.mode_b.worker_url');
        $secret = (string) config('joinera.mode_b.worker_secret');
        $timeout = max(5, (int) config('joinera.mode_b.staff_park.abandon_timeout', 30));

        if ($base === '') {
            return false;
        }

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->withHeaders($secret !== '' ? ['X-Mode-B-Worker-Secret' => $secret] : [])
                ->post($base.'/abandon', [
                    'session_id' => $workerSessionId,
                    'staff_session_id' => $workerSessionId,
                ]);
        } catch (Throwable) {
            return false;
        }

        if (! $response->successful()) {
            return false;
        }

        $payload = $response->json() ?? [];

        return ($payload['ok'] ?? false) === true;
    }

    public function extendStaffSession(string $workerSessionId): ?string
    {
        $base = (string) config('joinera.mode_b.worker_url');
        $secret = (string) config('joinera.mode_b.worker_secret');
        $timeout = max(5, (int) config('joinera.mode_b.staff_park.abandon_timeout', 30));

        if ($base === '') {
            return null;
        }

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->withHeaders($secret !== '' ? ['X-Mode-B-Worker-Secret' => $secret] : [])
                ->post($base.'/extend', [
                    'session_id' => $workerSessionId,
                    'staff_session_id' => $workerSessionId,
                ]);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $payload = $response->json() ?? [];
        if (($payload['ok'] ?? false) !== true) {
            return null;
        }

        $expires = $payload['expires_at'] ?? null;
        if (is_string($expires) && $expires !== '') {
            return $expires;
        }

        // ok without expires_at — empty string lets Laravel apply its own TTL.
        return '';
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function postJson(
        string $path,
        array $body,
        int $applicationId,
        bool $continueTimeout = false,
    ): ModeBBrowserResult {
        $base = (string) config('joinera.mode_b.worker_url');
        $secret = (string) config('joinera.mode_b.worker_secret');
        $timeout = $continueTimeout
            ? max(5, (int) config('joinera.mode_b.staff_park.continue_timeout', 180))
            : (int) config('joinera.mode_b.timeout', 120);

        if ($base === '') {
            throw new RuntimeException('joinera.mode_b.worker_url is not configured.');
        }

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->withHeaders($secret !== '' ? ['X-Mode-B-Worker-Secret' => $secret] : [])
                ->post($base.$path, $body);
        } catch (ConnectionException $e) {
            return ModeBBrowserResult::retryable('worker_timeout');
        } catch (Throwable $e) {
            if ($this->isTimeoutLike($e)) {
                return ModeBBrowserResult::retryable('worker_timeout');
            }
            throw $e;
        }

        if (! $response->successful()) {
            return ModeBBrowserResult::retryable('worker_http_'.$response->status());
        }

        /** @var array{outcome?: mixed, confirmation_reference?: mixed, detail?: mixed, form_plan?: mixed, staff_session_id?: mixed, live_view_url?: mixed, expires_at?: mixed} $payload */
        $payload = $response->json() ?? [];

        return $this->mapPayload($payload, $applicationId);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function mapPayload(array $payload, int $applicationId): ModeBBrowserResult
    {
        $outcomeRaw = is_string($payload['outcome'] ?? null) ? $payload['outcome'] : '';
        $outcome = ModeBBrowserOutcome::tryFrom($outcomeRaw);

        $confirmation = isset($payload['confirmation_reference']) && is_string($payload['confirmation_reference'])
            ? $payload['confirmation_reference']
            : null;
        $detail = isset($payload['detail']) && is_string($payload['detail'])
            ? $payload['detail']
            : null;
        $formPlan = isset($payload['form_plan']) && is_array($payload['form_plan'])
            ? $payload['form_plan']
            : null;
        $staffSessionId = isset($payload['staff_session_id']) && is_string($payload['staff_session_id'])
            ? $payload['staff_session_id']
            : null;
        $liveViewUrl = isset($payload['live_view_url']) && is_string($payload['live_view_url'])
            ? $payload['live_view_url']
            : null;
        $expiresAt = isset($payload['expires_at']) && is_string($payload['expires_at'])
            ? $payload['expires_at']
            : null;

        // Worker may emit hard_fail (agent stop). Treat as Staff hard stop, not soft retry.
        if ($outcome === null && $outcomeRaw === 'hard_fail') {
            return ModeBBrowserResult::identityMismatch(
                $detail !== null && $detail !== '' ? $detail : 'hard_fail',
                $formPlan,
            );
        }

        if ($outcome === null) {
            return ModeBBrowserResult::retryable('worker_invalid_outcome');
        }

        return match ($outcome) {
            ModeBBrowserOutcome::Success => ModeBBrowserResult::success(
                $confirmation ?? ('worker-'.$applicationId),
                $formPlan,
            ),
            ModeBBrowserOutcome::IdentityMismatch => ModeBBrowserResult::identityMismatch($detail, $formPlan),
            ModeBBrowserOutcome::Challenge => ModeBBrowserResult::challenge(
                $detail,
                $formPlan,
                $staffSessionId,
                $liveViewUrl,
                $expiresAt,
            ),
            ModeBBrowserOutcome::Retryable => ModeBBrowserResult::retryable($detail, $formPlan),
        };
    }

    private function isTimeoutLike(Throwable $e): bool
    {
        $msg = strtolower($e->getMessage());

        return str_contains($msg, 'timed out')
            || str_contains($msg, 'timeout')
            || str_contains($msg, 'curl error 28')
            || str_contains($msg, 'operation timed out');
    }
}
