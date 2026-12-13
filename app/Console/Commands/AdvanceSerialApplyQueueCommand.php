<?php

namespace App\Console\Commands;

use App\Services\Apply\AdvanceSerialApplyQueue;
use Illuminate\Console\Command;

class AdvanceSerialApplyQueueCommand extends Command
{
    protected $signature = 'apply:advance-serial-queue';

    protected $description = 'Start the next queued application when the global Mode B in-flight slot is free';

    public function handle(AdvanceSerialApplyQueue $advance): int
    {
        $result = $advance->handle();

        if (! $result['advanced']) {
            $this->info('No application advanced (slot busy or queue empty).');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Advanced application %d via %s.',
            $result['application_id'],
            $result['action'] ?? 'unknown',
        ));

        return self::SUCCESS;
    }
}
