<?php

/**
 * Week 1 ops helper — inventory company-form listings for cohort curation.
 * ApplyUrlPreference + AtsHintFromUrl gates; Softgarden form_path_hint; accept/reject buckets.
 * Prints counts + candidate IDs only (no secrets).
 *
 * Related: week1_db_snapshot.php (global counts), probe_intake.php (off-board by source),
 * week1_validate_cohort.php (cohort ledger PASS/FAIL).
 */

use App\Models\Listing;
use App\Support\LiveProofCohortValidator;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$validator = new LiveProofCohortValidator;

$withUrl = Listing::query()
    ->whereNotNull('apply_url')
    ->where('apply_url', '!=', '')
    ->orderByDesc('id')
    ->limit(500)
    ->get(['id', 'source', 'apply_url', 'title']);

$softgardenAccept = [];
$softgardenReject = [];
$otherAccept = [];
$otherReject = [];

foreach ($withUrl as $listing) {
    $row = $validator->classifyListing($listing);
    $bucket = $row['softgarden_curated'] ? 'softgarden' : 'other';

    if ($row['usable']) {
        if ($bucket === 'softgarden') {
            $softgardenAccept[] = $row;
        } else {
            $otherAccept[] = $row;
        }
    } elseif ($bucket === 'softgarden') {
        $softgardenReject[] = $row;
    } else {
        $otherReject[] = $row;
    }
}

$usableSoftgarden = count($softgardenAccept);
$usableOther = count($otherAccept);
$usableTotal = $usableSoftgarden + $usableOther;

$payload = [
    'listings_scanned' => $withUrl->count(),
    'scan_note' => 'Latest 500 listings with non-empty apply_url — use week1_db_snapshot.php for global counts',
    'usable_softgarden_curated' => $usableSoftgarden,
    'usable_other_company' => $usableOther,
    'usable_total' => $usableTotal,
    'rejected_softgarden_curated' => count($softgardenReject),
    'rejected_other' => count($otherReject),
    'softgarden_accept_sample' => array_slice($softgardenAccept, 0, 15),
    'softgarden_reject_sample' => array_slice($softgardenReject, 0, 10),
    'other_accept_sample' => array_slice($otherAccept, 0, 15),
    'other_reject_sample' => array_slice($otherReject, 0, 10),
    'week1_ready' => $usableSoftgarden >= LiveProofCohortValidator::SOFTGARDEN_TARGET
        && $usableTotal >= LiveProofCohortValidator::TARGET_N,
    'next' => $usableSoftgarden < LiveProofCohortValidator::SOFTGARDEN_TARGET
        ? 'Softgarden usable <8 — ops curate public form URLs, patch via week1_patch_apply_urls.php (same job/company), then fill cohort.json'
        : 'Fill api/storage/app/live-proof/cohort.json listing_ids then php scripts/week1_validate_cohort.php — do not CapSolver-gated queue until PM unlock',
];

echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
