<?php

/**
 * Upsert intake rows from JSONL produced by deploy/board_intake (--format upsert)
 * or the legacy deploy/httpx_board_intake.py scraper.
 * Each line: {"source":"azubiyo|ausbildung.de|arbeitsagentur.de", ...UpsertListing payload}
 * Prefer category = match_key (e.g. "mfa") so IndustryTaxonomy stays on-path.
 *
 * Biweekly host runner: deploy/run_board_intake_upsert.py
 * Usage: php scripts/upsert_intake_jsonl.php /path/to/listings.jsonl
 */

declare(strict_types=1);

use App\Exceptions\ListingDroppedException;
use App\Services\UpsertListing;
use Throwable;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$path = $argv[1] ?? '';
if ($path === '' || ! is_file($path)) {
    fwrite(STDERR, "usage: php scripts/upsert_intake_jsonl.php <file.jsonl>\n");
    exit(1);
}

/** @var UpsertListing $upsert */
$upsert = $app->make(UpsertListing::class);

$fh = fopen($path, 'r');
if ($fh === false) {
    fwrite(STDERR, "cannot open {$path}\n");
    exit(1);
}

$stats = [
    'lines' => 0,
    'created' => 0,
    'updated' => 0,
    'dropped' => 0,
    'errors' => 0,
];

while (($line = fgets($fh)) !== false) {
    $line = trim($line);
    if ($line === '') {
        continue;
    }
    $stats['lines']++;

    try {
        /** @var array<string, mixed> $row */
        $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        $stats['errors']++;
        continue;
    }

    $source = is_string($row['source'] ?? null) ? $row['source'] : '';
    if ($source === '') {
        $stats['errors']++;
        continue;
    }
    unset($row['source']);

    try {
        $result = $upsert->handle($source, $row);
        if ($result === null) {
            $stats['dropped']++;
            continue;
        }
        if ($result['created']) {
            $stats['created']++;
        } else {
            $stats['updated']++;
        }
    } catch (ListingDroppedException) {
        $stats['dropped']++;
    } catch (Throwable $e) {
        $stats['errors']++;
        if ($stats['errors'] <= 5) {
            fwrite(STDERR, 'err: '.$e->getMessage()."\n");
        }
    }
}

fclose($fh);

$total = (int) App\Models\Listing::query()->count();
$bySource = App\Models\Listing::query()
    ->selectRaw('source, count(*) as n')
    ->groupBy('source')
    ->pluck('n', 'source')
    ->all();

echo json_encode([
    'stats' => $stats,
    'listings_total' => $total,
    'by_source' => $bySource,
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), PHP_EOL;
