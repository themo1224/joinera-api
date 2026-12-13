<?php

namespace App\Http\Controllers;

use App\Services\StartManualBoardScrape;
use Illuminate\Http\JsonResponse;

class StaffListingScrapeController extends Controller
{
    public function __construct(
        private readonly StartManualBoardScrape $startManualBoardScrape,
    ) {}

    public function status(): JsonResponse
    {
        return response()->json($this->startManualBoardScrape->status());
    }

    public function store(): JsonResponse
    {
        $result = $this->startManualBoardScrape->handle();

        if (! $result['ok']) {
            return response()->json([
                'code' => $result['code'],
                'message' => 'A scrape is already running. Wait for it to finish.',
                'runId' => $result['run']->id,
            ], 409);
        }

        return response()->json([
            'ok' => true,
            'runId' => $result['run']->id,
            'lookbackDays' => $result['lookbackDays'],
            'sites' => $result['sites'],
        ], 202);
    }
}
