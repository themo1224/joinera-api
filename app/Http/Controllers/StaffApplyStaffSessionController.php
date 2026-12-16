<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\ApplyStaffSession;
use App\Services\Apply\AbandonApplyStaffSession;
use App\Services\Apply\ClaimApplyStaffSession;
use App\Services\Apply\ExtendApplyStaffSession;
use App\Services\Apply\ProbeApplyStaffSessionLive;
use App\Services\Apply\ResumeApplyStaffSession;
use App\Services\BuildApplicationOpsItem;
use App\Services\BuildApplyStaffSessionOpsItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StaffApplyStaffSessionController extends Controller
{
    public function __construct(
        private readonly BuildApplyStaffSessionOpsItem $buildSession,
        private readonly BuildApplicationOpsItem $buildApplication,
        private readonly ClaimApplyStaffSession $claimSession,
        private readonly ResumeApplyStaffSession $resumeSession,
        private readonly AbandonApplyStaffSession $abandonSession,
        private readonly ExtendApplyStaffSession $extendSession,
        private readonly ProbeApplyStaffSessionLive $probeLive,
    ) {}

    public function show(ApplyStaffSession $staffSession): JsonResponse
    {
        if (! $this->sessionVisible($staffSession)) {
            return response()->json(['code' => 'not_found', 'message' => 'Not found.'], 404);
        }

        return response()->json([
            'success' => true,
            'session' => $this->buildSession->handle($staffSession),
        ]);
    }

    public function claim(Request $request, ApplyStaffSession $staffSession): JsonResponse
    {
        if (! $this->sessionVisible($staffSession)) {
            return response()->json(['code' => 'not_found', 'message' => 'Not found.'], 404);
        }

        $result = $this->claimSession->handle($staffSession, $request->user());
        if (! $result['ok']) {
            return response()->json([
                'code' => $result['code'],
                'message' => $this->messageFor($result['code']),
            ], $result['code'] === 'expired' ? 410 : 409);
        }

        return response()->json([
            'success' => true,
            'session' => $this->buildSession->handle($result['session']),
        ]);
    }

    public function resume(Request $request, ApplyStaffSession $staffSession): JsonResponse
    {
        if (! $this->sessionVisible($staffSession)) {
            return response()->json(['code' => 'not_found', 'message' => 'Not found.'], 404);
        }

        $result = $this->resumeSession->handle($staffSession, $request->user());
        if (! $result['ok']) {
            $status = match ($result['code']) {
                'expired' => 410,
                'not_found' => 404,
                default => 409,
            };

            return response()->json([
                'code' => $result['code'],
                'message' => $this->messageFor($result['code']),
            ], $status);
        }

        return response()->json([
            'success' => true,
            'session' => $this->buildSession->handle($staffSession->fresh()),
            'application' => $this->buildApplication->handle($result['application']),
        ]);
    }

    public function abandon(Request $request, ApplyStaffSession $staffSession): JsonResponse
    {
        if (! $this->sessionVisible($staffSession)) {
            return response()->json(['code' => 'not_found', 'message' => 'Not found.'], 404);
        }

        $result = $this->abandonSession->handle($staffSession, $request->user());
        if (! $result['ok']) {
            return response()->json([
                'code' => $result['code'],
                'message' => $this->messageFor($result['code']),
            ], 409);
        }

        return response()->json([
            'success' => true,
            'session' => $this->buildSession->handle($result['session']),
        ]);
    }

    public function extend(Request $request, ApplyStaffSession $staffSession): JsonResponse
    {
        if (! $this->sessionVisible($staffSession)) {
            return response()->json(['code' => 'not_found', 'message' => 'Not found.'], 404);
        }

        $result = $this->extendSession->handle($staffSession, $request->user());
        if (! $result['ok']) {
            return response()->json([
                'code' => $result['code'],
                'message' => $this->messageFor($result['code']),
            ], $result['code'] === 'expired' ? 410 : 409);
        }

        return response()->json([
            'success' => true,
            'session' => $this->buildSession->handle($result['session']),
        ]);
    }

    public function liveHealth(ApplyStaffSession $staffSession): JsonResponse
    {
        if (! $this->sessionVisible($staffSession)) {
            return response()->json(['code' => 'not_found', 'message' => 'Not found.'], 404);
        }

        $result = $this->probeLive->handle($staffSession);
        if (! $result['ok']) {
            return response()->json([
                'ok' => false,
                'code' => $result['code'],
                'message' => $this->messageFor($result['code']),
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'alive' => $result['alive'],
            'session' => $this->buildSession->handle($result['session']),
            'viewport' => $result['viewport'],
            'workerStatus' => $result['workerStatus'],
        ]);
    }

    private function sessionVisible(ApplyStaffSession $session): bool
    {
        $session->loadMissing('application.user');
        $user = $session->application?->user;

        return $user !== null && $user->role === Role::User;
    }

    private function messageFor(string $code): string
    {
        return match ($code) {
            'expired' => 'Live browser session ended.',
            'unavailable' => 'Live browser session is not available.',
            'worker_unavailable' => 'Live browser worker is unavailable.',
            'application_already_submitted' => 'Application is already submitted.',
            'apply_in_progress' => 'An apply attempt is already in progress.',
            'not_found' => 'Not found.',
            default => 'Staff live session action failed.',
        };
    }
}
