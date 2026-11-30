<?php

use App\Services\ArbeitsagenturDe\LaravelArbeitsagenturDeHttpClient;
use App\Services\Azubiyo\LaravelAzubiyoHttpClient;

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$out = [];

try {
    $az = app(LaravelAzubiyoHttpClient::class)->get('https://www.azubiyo.de/stellenmarkt/');
    $out['azubiyo'] = ['ok' => true, 'bytes' => strlen($az)];
} catch (Throwable $e) {
    $out['azubiyo'] = ['ok' => false, 'error' => $e->getMessage()];
}

try {
    $ba = app(LaravelArbeitsagenturDeHttpClient::class)->get(
        'https://rest.arbeitsagentur.de/jobboerse/jobsuche-service/pc/v6/jobs?was=Fachinformatiker&page=1&size=1'
    );
    $out['arbeitsagentur'] = ['ok' => true, 'bytes' => strlen($ba), 'snip' => substr($ba, 0, 120)];
} catch (Throwable $e) {
    $out['arbeitsagentur'] = ['ok' => false, 'error' => $e->getMessage()];
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
