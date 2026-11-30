<?php

/**
 * Week 1 ops helper — upgrade listing.apply_url from an ops-curated patch file.
 * NEVER invents URLs or candidate facts. Same job/company only (ops responsibility).
 * Quality-gated via ApplyUrlPreference + AtsHintFromUrl.
 *
 * Input (gitignored): api/storage/app/live-proof/apply_url_patches.json
 * {
 *   "patches": [
 *     { "listing_id": 123, "apply_url": "https://acme.softgarden.io/job/1/Bewerbung" }
 *   ]
 * }
 *
 * Usage: php scripts/week1_patch_apply_urls.php
 * Dry-run: php scripts/week1_patch_apply_urls.php --dry-run
 */

use App\Models\Listing;
use App\Support\ApplyUrlPreference;
use App\Support\AtsHintFromUrl;
use App\Support\LiveProofCohortValidator;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$dryRun = in_array('--dry-run', $argv ?? [], true);
$path = storage_path('app/live-proof/apply_url_patches.json');
$atsHint = new AtsHintFromUrl;
$validator = new LiveProofCohortValidator;

if (! is_file($path)) {
    echo json_encode([
        'ok' => false,
        'dry_run' => $dryRun,
        'path' => $path,
        'errors' => [
            'apply_url_patches.json missing — create under api/storage/app/live-proof/ with patches[{listing_id, apply_url}] for same job/company only',
        ],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit(1);
}

$decoded = json_decode((string) file_get_contents($path), true);
if (! is_array($decoded) || ! is_array($decoded['patches'] ?? null)) {
    echo json_encode([
        'ok' => false,
        'dry_run' => $dryRun,
        'path' => $path,
        'errors' => ['Invalid JSON — expected { "patches": [ { "listing_id": N, "apply_url": "https://…" } ] }'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
    exit(1);
}

$applied = [];
$skipped = [];
$errors = [];

foreach ($decoded['patches'] as $index => $patch) {
    if (! is_array($patch)) {
        $errors[] = "patches[{$index}] is not an object";

        continue;
    }

    $listingId = isset($patch['listing_id']) && is_numeric($patch['listing_id'])
        ? (int) $patch['listing_id']
        : 0;
    $applyUrl = isset($patch['apply_url']) && is_string($patch['apply_url'])
        ? trim($patch['apply_url'])
        : '';

    if ($listingId < 1 || $applyUrl === '') {
        $errors[] = "patches[{$index}] needs numeric listing_id and non-empty apply_url";

        continue;
    }

    /** @var Listing|null $listing */
    $listing = Listing::query()->find($listingId);
    if ($listing === null) {
        $skipped[] = [
            'listing_id' => $listingId,
            'reason' => 'listing_not_found',
        ];

        continue;
    }

    $source = (string) ($listing->source ?? '');
    $issue = ApplyUrlPreference::companyApplyUrlIssue($source, $applyUrl);
    if ($issue !== null) {
        $skipped[] = [
            'listing_id' => $listingId,
            'reason' => $issue,
            'apply_url' => $applyUrl,
        ];

        continue;
    }

    $ats = $atsHint->infer($applyUrl);
    $before = is_string($listing->apply_url) ? $listing->apply_url : null;

    if (! $dryRun) {
        $listing->apply_url = $applyUrl;
        $listing->save();
    }

    $applied[] = [
        'listing_id' => $listingId,
        'before' => $before,
        'after' => $applyUrl,
        'ats' => $ats,
        'softgarden_curated' => $atsHint->isSoftgardenCurated($ats),
        'form_path_hint' => $validator->formPathHint($applyUrl),
        'dry_run' => $dryRun,
    ];
}

$ok = $errors === [] && $skipped === [] && $applied !== [];
if ($applied === [] && $errors === [] && $skipped !== []) {
    $ok = false;
}

echo json_encode([
    'ok' => $ok && ($errors === []),
    'dry_run' => $dryRun,
    'path' => $path,
    'applied_count' => count($applied),
    'skipped_count' => count($skipped),
    'applied' => $applied,
    'skipped' => $skipped,
    'errors' => $errors,
    'reminder' => 'Same job/company only. Then update cohort.json listing_ids and run week1_validate_cohort.php. Do not CapSolver-gated queue until PM unlock.',
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;

exit(($errors === [] && count($applied) > 0) ? 0 : 1);
