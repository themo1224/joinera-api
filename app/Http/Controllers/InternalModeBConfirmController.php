<?php

namespace App\Http\Controllers;

use App\Services\Apply\SuggestModeBConfirm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Internal Mode B AI confirmation judge (shared worker secret).
 */
class InternalModeBConfirmController extends Controller
{
    public function __invoke(Request $request, SuggestModeBConfirm $suggest): JsonResponse
    {
        $snapshot = $request->input('snapshot');
        if (! is_array($snapshot)) {
            return response()->json([
                'verdict' => null,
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
