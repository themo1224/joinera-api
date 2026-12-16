<?php

namespace App\Services\Apply;

use App\Models\ApplyStaffSession;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Staff/Admin: check whether the worker still holds the parked live browser.
 * Marks the session dead with release_reason=worker_gone when meta is missing.
 */
class ProbeApplyStaffSessionLive
{
    public function __construct(
        private readonly ReleaseApplyStaffSessionFromWorker $releaseFromWorker,
    ) {}

    /**
     * @return array{
     *     ok: true,
     *     alive: bool,
     *     session: ApplyStaffSession,
     *     viewport: array{width: int, height: int}|null,
     *     workerStatus: string|null
     * }|array{ok: false, code: string}
     */
    public function handle(ApplyStaffSession $session): array
    {
        $session->refresh();

        if (! $session->isOpen() || $session->isExpiredClock()) {
            if ($session->isOpen() && $session->isExpiredClock()) {
                $this->releaseFromWorker->handle(
                    (string) $session->worker_session_id,
                    ReleaseApplyStaffSessionFromWorker::REASON_EXPIRED,
                );
                $session->refresh();
            }

            return [
                'ok' => true,
                'alive' => false,
                'session' => $session,
                'viewport' => null,
                'workerStatus' => null,
            ];
        }

        $metaUrl = $this->metaUrl($session);
        if ($metaUrl === null) {
            return ['ok' => false, 'code' => 'invalid_live_url'];
        }

        try {
            $response = Http::timeout(5)
                ->acceptJson()
                ->get($metaUrl);
        } catch (Throwable) {
            // Transient network blips must not kill a parked browser — claim/live-view
            // can still succeed via the public URL Staff browsers use.
            return [
                'ok' => true,
                'alive' => false,
                'session' => $session,
                'viewport' => null,
                'workerStatus' => null,
            ];
        }

        if ($response->status() === 404) {
            $this->markWorkerGone($session);

            return [
                'ok' => true,
                'alive' => false,
                'session' => $session->fresh() ?? $session,
                'viewport' => null,
                'workerStatus' => null,
            ];
        }

        if (! $response->successful()) {
            // 5xx / gateway errors: report dead for UI, keep DB open so Staff can retry.
            return [
                'ok' => true,
                'alive' => false,
                'session' => $session,
                'viewport' => null,
                'workerStatus' => null,
            ];
        }

        /** @var array{ok?: mixed, status?: mixed, detail?: mixed, viewport?: mixed} $payload */
        $payload = $response->json() ?? [];
        $alive = ($payload['ok'] ?? false) === true;

        if (! $alive) {
            // Worker explicitly says the park is gone — sync Laravel so Take over cannot claim a ghost.
            $this->markWorkerGone($session);

            return [
                'ok' => true,
                'alive' => false,
                'session' => $session->fresh() ?? $session,
                'viewport' => null,
                'workerStatus' => is_string($payload['status'] ?? null) ? $payload['status'] : null,
            ];
        }

        $viewport = null;
        if (is_array($payload['viewport'] ?? null)) {
            $width = (int) ($payload['viewport']['width'] ?? 0);
            $height = (int) ($payload['viewport']['height'] ?? 0);
            if ($width > 0 && $height > 0) {
                $viewport = ['width' => $width, 'height' => $height];
            }
        }

        return [
            'ok' => true,
            'alive' => true,
            'session' => $session,
            'viewport' => $viewport,
            'workerStatus' => is_string($payload['status'] ?? null) ? $payload['status'] : null,
        ];
    }

    private function markWorkerGone(ApplyStaffSession $session): void
    {
        $this->releaseFromWorker->handle(
            (string) $session->worker_session_id,
            ReleaseApplyStaffSessionFromWorker::REASON_WORKER_GONE,
        );
    }

    /**
     * Prefer the internal Docker worker URL for API→worker probes.
     * Public live_view_url is for Staff browsers; hairpin NAT from api can be flaky.
     */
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
