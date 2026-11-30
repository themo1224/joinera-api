<?php

/**
 * Week 1 — global listing URL counts (AtsHintFromUrl buckets, same as KPI Softgarden slice).
 */

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Listing;
use App\Support\AtsHintFromUrl;
use Illuminate\Support\Facades\DB;

$atsHint = new AtsHintFromUrl;
$withUrlListings = Listing::query()
    ->whereNotNull('apply_url')
    ->where('apply_url', '!=', '')
    ->get(['id', 'apply_url']);

$sg = 0;
$sl = 0;
$pe = 0;
foreach ($withUrlListings as $listing) {
    $bucket = $atsHint->infer((string) $listing->apply_url);
    if ($bucket === AtsHintFromUrl::BUCKET_SOFTGARDEN) {
        $sg++;
    } elseif ($bucket === AtsHintFromUrl::BUCKET_SWISSLIFE) {
        $sl++;
    } elseif ($bucket === AtsHintFromUrl::BUCKET_PERSONIO) {
        $pe++;
    }
}

$candidates = DB::select('select id, status from candidates order by id desc limit 15');
$apps = DB::select('select status, count(*) as c from applications group by status order by c desc');

echo json_encode([
    'listings_with_url' => $withUrlListings->count(),
    'softgarden_url_count' => $sg,
    'swisslife_url_count' => $sl,
    'personio_url_count' => $pe,
    'ats_hint_note' => 'Counts via AtsHintFromUrl (not ILIKE substring)',
    'candidates' => $candidates,
    'applications_by_status' => $apps,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
