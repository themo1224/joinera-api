<?php

namespace App\Http\Controllers;

use App\Services\Apply\SuggestModeBScene;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Internal Mode B AI scene classifier (shared worker secret).
 */
class InternalModeBSceneController extends Controller
{
    public function __invoke(Request $request, SuggestModeBScene $suggest): JsonResponse
    {
        $snapshot = $request->input('snapshot');
        if (! is_array($snapshot)) {
            return response()->json([
                'scene' => null,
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
