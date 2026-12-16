<?php

namespace App\Http\Controllers;

use App\Services\Apply\ReleaseApplyStaffSessionFromWorker;
use App\Services\BuildApplyStaffSessionOpsItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Worker → API: parked live session released (capacity / expire / worker_gone).
 */
class InternalModeBStaffSessionReleaseController extends Controller
{
    public function __invoke(
        Request $request,
        ReleaseApplyStaffSessionFromWorker $release,
        BuildApplyStaffSessionOpsItem $buildSession,
    ): JsonResponse {
        $workerSessionId = trim((string) $request->input('worker_session_id', $request->input('session_id', '')));
        $reason = trim((string) $request->input('reason', ''));

        if ($workerSessionId === '') {
            return response()->json(['ok' => false, 'code' => 'missing_session_id'], 422);
        }

        $result = $release->handle($workerSessionId, $reason);
        if (! $result['ok']) {
            return response()->json(['ok' => false, 'code' => $result['code']], 422);
        }

        $session = $result['session'];

        return response()->json([
            'ok' => true,
            'session' => $session !== null ? $buildSession->handle($session) : null,
        ]);
    }
}
