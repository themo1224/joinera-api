<?php

/**
 * Week 1 — validate api/storage/app/live-proof/cohort.json before CapSolver-gated queue.
 * Exit 0 only when listing_ids ≥ target_n (25) and Softgarden curated usable ≥ softgarden_target (8).
 * Never submits; never prints secrets.
 */

use App\Support\LiveProofCohortValidator;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$path = storage_path('app/live-proof/cohort.json');
$validator = new LiveProofCohortValidator;

if (! is_file($path)) {
    $payload = [
        'ok' => false,
        'path' => $path,
        'errors' => [
            'cohort.json missing — copy docs/live-proof/cohort.example.json → api/storage/app/live-proof/cohort.json and fill listing_ids',
        ],
        'guardrail' => 'Do not Staff-queue Softgarden-heavy Week 1 for 70% KPI until CapSolver PM unlock + this validator passes',
    ];
    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit(1);
}

$decoded = json_decode((string) file_get_contents($path), true);
if (! is_array($decoded)) {
    $payload = [
        'ok' => false,
        'path' => $path,
        'errors' => ['cohort.json is not valid JSON object'],
        'guardrail' => 'Do not Staff-queue Softgarden-heavy Week 1 for 70% KPI until CapSolver PM unlock + this validator passes',
    ];
    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit(1);
}

$result = $validator->validate($decoded);
$payload = array_merge($result, [
    'path' => $path,
    'week' => $decoded['week'] ?? null,
    'rejected_ledger_count' => is_array($decoded['rejected'] ?? null) ? count($decoded['rejected']) : 0,
    'guardrail' => 'Do not Staff-queue Softgarden-heavy Week 1 for 70% KPI until CapSolver PM unlock + this validator passes',
    'note' => 'Cohort is ops ledger only — ModeBThankYouKpi weekVolume counts eligible attempts, not these IDs',
]);

echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
exit($result['ok'] ? 0 : 1);
