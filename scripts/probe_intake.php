<?php

use Illuminate\Support\Facades\DB;

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$listings = DB::table('listings')
    ->selectRaw('source, count(*) as n')
    ->groupBy('source')
    ->orderByDesc('n')
    ->get();

$urls = DB::table('listings')
    ->selectRaw("
        source,
        count(*) as total,
        sum(case when apply_url is null or apply_url = '' then 1 else 0 end) as missing_apply,
        sum(case
            when apply_url is not null
             and apply_url <> ''
             and apply_url not like '%ausbildung.de%'
             and apply_url not like '%azubiyo%'
             and apply_url not like '%arbeitsagentur.de%'
            then 1 else 0 end) as off_board_apply
    ")
    ->groupBy('source')
    ->get();

$samples = DB::table('listings')
    ->select(['id', 'source', 'title', 'apply_url', 'url'])
    ->orderByDesc('id')
    ->limit(9)
    ->get();

echo json_encode([
    'listings_by_source' => $listings,
    'apply_url_quality' => $urls,
    'matches' => DB::table('candidate_listing_matches')->count(),
    'applications' => DB::table('applications')->count(),
    'intake_sites' => DB::table('intake_run_sites')->orderByDesc('id')->limit(9)->get([
        'id', 'intake_run_id', 'site', 'status', 'error', 'listings_created',
    ]),
    'jobs' => DB::table('jobs')->selectRaw('queue, count(*) as n')->groupBy('queue')->get(),
    'samples' => $samples,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
