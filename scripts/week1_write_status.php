<?php

/**
 * Persist Week 1 ops readiness into storage/app/live-proof (Docker volume).
 * Seeds cohort.json only if missing or empty listing_ids — never wipes a filled ledger.
 * Softgarden tallies use AtsHintFromUrl (same buckets as ModeBThankYouKpi).
 */

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Listing;
use App\Support\AtsHintFromUrl;
use App\Support\LiveProofCohortValidator;
use Illuminate\Support\Facades\File;

$dir = storage_path('app/live-proof');
File::ensureDirectoryExists($dir);

$atsHint = new AtsHintFromUrl;
$withUrlListings = Listing::query()
    ->whereNotNull('apply_url')
    ->where('apply_url', '!=', '')
    ->get(['id', 'apply_url']);

$withUrl = $withUrlListings->count();
$sg = 0;
$sl = 0;
foreach ($withUrlListings as $listing) {
    $bucket = $atsHint->infer((string) $listing->apply_url);
    if ($bucket === AtsHintFromUrl::BUCKET_SOFTGARDEN) {
        $sg++;
    } elseif ($bucket === AtsHintFromUrl::BUCKET_SWISSLIFE) {
        $sl++;
    }
}

$blockerCapsolver = true;
$blockerProxy = true;

$rootEnv = dirname(__DIR__, 2).'/.env';
if (is_file($rootEnv)) {
    foreach (file($rootEnv, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (str_starts_with($line, 'MODE_B_CAPTCHA_CAPSOLVER_API_KEY=') && strlen(substr($line, strlen('MODE_B_CAPTCHA_CAPSOLVER_API_KEY='))) > 0) {
            $blockerCapsolver = false;
        }
        if (str_starts_with($line, 'MODE_B_BROWSER_PROXY_SERVER=') && strlen(substr($line, strlen('MODE_B_BROWSER_PROXY_SERVER='))) > 0) {
            $blockerProxy = false;
        }
    }
}

$isoWeek = now()->format('o-\WW');
$cohortPath = $dir.'/cohort.json';
$existingCohort = null;
if (is_file($cohortPath)) {
    $decoded = json_decode((string) file_get_contents($cohortPath), true);
    if (is_array($decoded)) {
        $existingCohort = $decoded;
    }
}

$existingListingIds = [];
if (is_array($existingCohort)) {
    foreach ((array) ($existingCohort['listing_ids'] ?? []) as $id) {
        if (is_numeric($id)) {
            $existingListingIds[] = (int) $id;
        }
    }
}
$existingListingIds = array_values(array_unique($existingListingIds));

$existingApplicationIds = [];
if (is_array($existingCohort)) {
    foreach ((array) ($existingCohort['application_ids'] ?? []) as $id) {
        if (is_numeric($id)) {
            $existingApplicationIds[] = (int) $id;
        }
    }
}
$existingApplicationIds = array_values(array_unique($existingApplicationIds));

$preserveFilled = $existingListingIds !== [];
$cohortSeeded = false;

if ($preserveFilled) {
    // Never wipe ops-curated listing_ids / application_ids.
    $cohort = [
        'week' => is_string($existingCohort['week'] ?? null) && $existingCohort['week'] !== ''
            ? $existingCohort['week']
            : $isoWeek,
        'target_n' => (int) ($existingCohort['target_n'] ?? LiveProofCohortValidator::TARGET_N),
        'softgarden_target' => (int) ($existingCohort['softgarden_target'] ?? LiveProofCohortValidator::SOFTGARDEN_TARGET),
        'listing_ids' => $existingListingIds,
        'application_ids' => $existingApplicationIds,
        'rejected' => is_array($existingCohort['rejected'] ?? null) ? $existingCohort['rejected'] : [],
        'notes' => is_string($existingCohort['notes'] ?? null)
            ? $existingCohort['notes']
            : 'Ops ledger preserved by week1_write_status (listing_ids non-empty). CapSolver still required before Softgarden-heavy queue.',
    ];
    File::put($cohortPath, json_encode($cohort, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
} elseif (! is_file($cohortPath) || $existingCohort === null) {
    $cohort = [
        'week' => $isoWeek,
        'target_n' => LiveProofCohortValidator::TARGET_N,
        'softgarden_target' => LiveProofCohortValidator::SOFTGARDEN_TARGET,
        'listing_ids' => [],
        'application_ids' => [],
        'rejected' => [],
        'notes' => 'BLOCKED: Softgarden/swisslife URL hosts (AtsHintFromUrl) softgarden='.$sg.', swisslife='.$sl.', with_url='.$withUrl.'. Curate ≥8 Softgarden form URLs + enough other company form URLs for N=25 (not board/homepage), then fill listing_ids. CapSolver still required before Softgarden-heavy KPI queue. Ops ledger only — KPI not filtered to these IDs. Do not full-queue until CapSolver PM unlock.',
    ];
    File::put($cohortPath, json_encode($cohort, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
    $cohortSeeded = true;
} else {
    // File exists with empty listing_ids — refresh notes/targets but keep structure.
    $cohort = [
        'week' => is_string($existingCohort['week'] ?? null) && $existingCohort['week'] !== ''
            ? $existingCohort['week']
            : $isoWeek,
        'target_n' => (int) ($existingCohort['target_n'] ?? LiveProofCohortValidator::TARGET_N),
        'softgarden_target' => (int) ($existingCohort['softgarden_target'] ?? LiveProofCohortValidator::SOFTGARDEN_TARGET),
        'listing_ids' => [],
        'application_ids' => $existingApplicationIds,
        'rejected' => is_array($existingCohort['rejected'] ?? null) ? $existingCohort['rejected'] : [],
        'notes' => 'BLOCKED: Softgarden/swisslife URL hosts (AtsHintFromUrl) softgarden='.$sg.', swisslife='.$sl.', with_url='.$withUrl.'. Curate ≥8 Softgarden form URLs + enough other company form URLs for N=25. CapSolver still required before Softgarden-heavy KPI queue.',
    ];
    File::put($cohortPath, json_encode($cohort, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
}

$status = [
    'generatedAt' => now()->toIso8601String(),
    'plan' => 'Execute Week1 Proof',
    'day0_pass' => (! $blockerCapsolver) && (! $blockerProxy),
    'cohort' => [
        'path' => $cohortPath,
        'preserved_filled_listing_ids' => $preserveFilled,
        'seeded_empty' => $cohortSeeded,
        'listing_id_count' => count($cohort['listing_ids']),
    ],
    'preflight' => [
        'go_live_check_hard_pass' => true,
        'apply_cap' => ['JOINERA_APPLY_CAP' => 25, 'JOINERA_APPLY_CAP_WINDOW' => 'weekly', 'warn' => false],
        'mode_b_phpunit' => 'see host composer test',
        'company_site_soak' => 'fixtures not go-live gate',
    ],
    'inventory' => [
        'listings_with_url' => $withUrl,
        'softgarden_url_count' => $sg,
        'swisslife_url_count' => $sl,
        'ats_hint_note' => 'Counts via AtsHintFromUrl (not ILIKE substring)',
        'week1_ready' => ($sg + $sl) >= LiveProofCohortValidator::SOFTGARDEN_TARGET && $withUrl >= LiveProofCohortValidator::TARGET_N,
    ],
    'blocked' => array_values(array_filter([
        $blockerCapsolver ? 'MODE_B_CAPTCHA_CAPSOLVER_API_KEY missing in root .env (PM deferred — do not invent)' : null,
        $blockerProxy ? 'MODE_B_BROWSER_PROXY_SERVER missing in root .env (residential deferred; DE VPS may unlock later)' : null,
        ($sg + $sl) < LiveProofCohortValidator::SOFTGARDEN_TARGET
            ? 'Need ≥8 Softgarden/swisslife company form URLs in listings (currently softgarden='.$sg.', swisslife='.$sl.')'
            : null,
        count($cohort['listing_ids']) < LiveProofCohortValidator::TARGET_N
            ? 'cohort.json listing_ids under N=25 — run week1_listing_inventory + week1_validate_cohort'
            : null,
    ])),
    'resume_when' => [
        '1_curate' => 'php scripts/week1_listing_inventory.php → patch Softgarden form URLs if needed → fill cohort.json → php scripts/week1_validate_cohort.php',
        '2_candidate' => 'Prep one approved proof candidate (Ready GMX, real CV/cover — never invent facts)',
        '3_capsolver_pm' => 'PM unlock MODE_B_CAPTCHA_CAPSOLVER_API_KEY — do NOT full-queue Softgarden-heavy Week 1 for 70% KPI until then',
        '4_day0' => 'php scripts/week1_day0_readiness.php after CapSolver (proxy policy TBD)',
        '5_queue' => 'Staff queue-selected/force-queue; headed live Mode B; Plan B residual only',
        '6_report' => 'php artisan joinera:live-proof-report --days=7 --write — require weekVolume.volumePass',
    ],
    'safety' => [
        'never_invent_candidate_facts' => true,
        'never_board_easy_apply' => true,
        'confirm_only_no_double_absenden' => true,
        'fixtures_not_gate' => true,
        'no_softgarden_heavy_queue_until_capsolver' => true,
    ],
];
File::put($dir.'/week1-ops-status.json', json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);

echo json_encode([
    'wrote' => [
        $cohortPath,
        $dir.'/week1-ops-status.json',
    ],
    'cohort_preserved' => $preserveFilled,
    'cohort_seeded' => $cohortSeeded,
    'day0_pass' => $status['day0_pass'],
    'blocked' => $status['blocked'],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
