<?php

namespace App\Http\Controllers;

use App\Models\ApplyStaffSession;
use App\Services\BuildApplyStaffSessionOpsItem;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Worker → API: bump expires_at while Staff is actively sending live input.
 */
class InternalModeBStaffSessionExtendController extends Controller
{
    public function __invoke(
        Request $request,
        BuildApplyStaffSessionOpsItem $buildSession,
    ): JsonResponse {
        $workerSessionId = trim((string) $request->input('worker_session_id', $request->input('session_id', '')));
        if ($workerSessionId === '') {
            return response()->json(['ok' => false, 'code' => 'missing_session_id'], 422);
        }

        $expiresRaw = $request->input('expires_at');
        $ttlMinutes = max(5, (int) config('joinera.mode_b.staff_park.ttl_minutes', 15));

        $session = DB::transaction(function () use ($workerSessionId, $expiresRaw, $ttlMinutes) {
            /** @var ApplyStaffSession|null $locked */
            $locked = ApplyStaffSession::query()
                ->where('worker_session_id', $workerSessionId)
                ->lockForUpdate()
                ->first();
            if ($locked === null || ! $locked->isOpen()) {
                return null;
            }

            $expiresAt = now()->addMinutes($ttlMinutes);
            if (is_string($expiresRaw) && trim($expiresRaw) !== '') {
                try {
                    $expiresAt = Carbon::parse($expiresRaw);
                } catch (\Throwable) {
                    // Keep Laravel TTL bump.
                }
            }
            $locked->expires_at = $expiresAt;
            $locked->save();

            return $locked->fresh();
        });

        if ($session === null) {
            return response()->json(['ok' => false, 'code' => 'unavailable'], 404);
        }

        return response()->json([
            'ok' => true,
            'session' => $buildSession->handle($session),
        ]);
    }
}
