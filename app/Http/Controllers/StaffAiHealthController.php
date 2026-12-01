<?php

namespace App\Http\Controllers;

use App\Services\Ai\AiHealthProbe;
use Illuminate\Http\JsonResponse;

class StaffAiHealthController extends Controller
{
    public function __construct(
        private readonly AiHealthProbe $healthProbe,
    ) {}

    public function show(): JsonResponse
    {
        $result = $this->healthProbe->probe();

        $status = match ($result['overall']) {
            'ok' => 200,
            'degraded' => 200,
            default => 503,
        };

        return response()->json($result, $status);
    }
}
