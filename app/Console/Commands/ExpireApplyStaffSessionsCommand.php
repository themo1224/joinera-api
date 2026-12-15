<?php

namespace App\Console\Commands;

use App\Services\Apply\ExpireApplyStaffSessions;
use Illuminate\Console\Command;

class ExpireApplyStaffSessionsCommand extends Command
{
    protected $signature = 'apply:expire-staff-sessions';

    protected $description = 'Expire parked Staff live-browser sessions past TTL and release worker browsers';

    public function handle(ExpireApplyStaffSessions $expire): int
    {
        $count = $expire->handle();
        $this->info("Expired {$count} staff live session(s).");

        return self::SUCCESS;
    }
}
