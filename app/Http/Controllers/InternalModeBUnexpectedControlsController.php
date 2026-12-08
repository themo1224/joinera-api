<?php

namespace App\Http\Controllers;

use App\Services\Apply\SuggestModeBUnexpectedControls;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Internal Mode B AI unexpected-controls resolver (shared worker secret).
 */
class InternalModeBUnexpectedControlsController extends Controller
{
    public function __invoke(Request $request, SuggestModeBUnexpectedControls $suggest): JsonResponse
    {
        $snapshot = $request->input('snapshot');
        if (! is_array($snapshot)) {
            return response()->json([
                'actions' => [],
                'blockers' => [],
                'ready_to_submit' => false,
                'source' => 'ai_refuse',
                'refuse_reason' => 'unsure',
                'model' => null,
            ], 422);
        }

        return response()->json($suggest->handle($snapshot));
    }
}
