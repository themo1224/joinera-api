<?php

namespace App\Console\Commands;

use App\Services\Apply\ReclaimStaleApplyAttempts;
use Illuminate\Console\Command;

class ReclaimStaleApplyAttemptsCommand extends Command
{
    protected $signature = 'apply:reclaim-stale-attempts
                            {--seconds= : Override stale age in seconds (default 1200)}';

    protected $description = 'Finalize open apply attempts older than the Mode B unique/overlap window';

    public function handle(ReclaimStaleApplyAttempts $reclaim): int
    {
        $secondsOption = $this->option('seconds');
        $seconds = is_numeric($secondsOption) ? (int) $secondsOption : null;

        $result = $reclaim->handle($seconds);

        $this->info("Reclaimed {$result['reclaimed']} stale open apply attempt(s).");
        $this->info("Escalated {$result['escalated']} stuck applying application(s).");

        return self::SUCCESS;
    }
}
