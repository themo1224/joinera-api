<?php

namespace App\Http\Controllers;

use App\Services\Apply\SuggestModeBFormMap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Internal Mode B AI form-map (shared worker secret). Plan 40.
 */
class InternalModeBFormMapController extends Controller
{
    public function __invoke(Request $request, SuggestModeBFormMap $suggest): JsonResponse
    {
        $snapshot = $request->input('snapshot');
        if (! is_array($snapshot)) {
            return response()->json([
                'mappings' => [],
                'source' => 'ai_refuse',
                'refuse_reason' => 'unsure',
                'model' => null,
            ], 422);
        }

        return response()->json($suggest->handle($snapshot));
    }
}
