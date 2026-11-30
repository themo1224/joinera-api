<?php

use App\Jobs\RunSiteIntakeJob;
use App\Models\IntakeRun;

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$sites = array_slice($argv, 1);
if ($sites === []) {
    $sites = ['azubiyo', 'arbeitsagentur.de'];
}

$run = IntakeRun::query()->create([
    'started_at' => now(),
    'finished_at' => null,
]);

$queue = (string) config('joinera.queues.intake', 'intake');
foreach ($sites as $site) {
    RunSiteIntakeJob::dispatch($run->id, $site)->onQueue($queue);
    echo "dispatched {$site} run={$run->id}\n";
}
