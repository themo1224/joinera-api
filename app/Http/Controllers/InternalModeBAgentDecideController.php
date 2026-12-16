<?php

namespace App\Http\Controllers;

use App\Services\Apply\SuggestModeBAgentDecide;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Internal Mode B AI AgentTurn tool picker (shared worker secret).
 */
class InternalModeBAgentDecideController extends Controller
{
    public function __invoke(Request $request, SuggestModeBAgentDecide $suggest): JsonResponse
    {
        $snapshot = $request->input('snapshot');
        if (! is_array($snapshot)) {
            return response()->json([
                'tool' => null,
                'confidence' => null,
                'reason' => null,
                'refuse_reason' => 'ai_refuse',
                'source' => 'ai_refuse',
                'model' => null,
            ], 422);
        }

        return response()->json($suggest->handle($snapshot));
    }
}
