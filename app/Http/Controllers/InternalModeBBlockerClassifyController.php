<?php

namespace App\Http\Controllers;

use App\Services\Apply\SuggestModeBBlockerClassify;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Internal Mode B post-submit blocker / page-state classify (shared worker secret).
 */
class InternalModeBBlockerClassifyController extends Controller
{
    public function __invoke(Request $request, SuggestModeBBlockerClassify $suggest): JsonResponse
    {
        $snapshot = $request->input('snapshot');
        if (! is_array($snapshot)) {
            return response()->json([
                'kind' => null,
                'labels' => [],
                'confidence' => null,
                'matched_phrase' => null,
                'reason' => null,
                'refuse_reason' => 'ai_refuse',
                'source' => 'ai_refuse',
                'model' => null,
            ], 422);
        }

        return response()->json($suggest->handle($snapshot));
    }
}
