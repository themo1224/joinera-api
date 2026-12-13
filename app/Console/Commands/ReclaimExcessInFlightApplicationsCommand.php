<?php

namespace App\Console\Commands;

use App\Services\Apply\ReclaimExcessInFlightApplications;
use Illuminate\Console\Command;

class ReclaimExcessInFlightApplicationsCommand extends Command
{
    protected $signature = 'apply:reclaim-excess-in-flight';

    protected $description = 'Demote surplus preparing_docs/applying applications back to queued (keep max_in_flight)';

    public function handle(ReclaimExcessInFlightApplications $reclaim): int
    {
        $result = $reclaim->handle();

        $this->info(sprintf(
            'Kept %d in-flight; demoted %d to queued; closed %d open claim(s).',
            count($result['kept']),
            count($result['demoted']),
            $result['claims_closed'],
        ));

        if ($result['kept'] !== []) {
            $this->line('Kept: '.implode(', ', $result['kept']));
        }
        if ($result['demoted'] !== []) {
            $this->line('Demoted: '.implode(', ', $result['demoted']));
        }

        return self::SUCCESS;
    }
}
