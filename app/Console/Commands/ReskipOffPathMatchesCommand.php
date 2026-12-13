<?php

namespace App\Console\Commands;

use App\Services\ReskipOffPathMatches;
use Illuminate\Console\Command;

class ReskipOffPathMatchesCommand extends Command
{
    protected $signature = 'matches:reskip-off-path {--user= : Limit to one candidate user id}';

    protected $description = 'Hard-skip proposed/review matches whose listing is outside Joinera training paths';

    public function handle(ReskipOffPathMatches $reskip): int
    {
        $userOption = $this->option('user');
        $userId = is_numeric($userOption) ? (int) $userOption : null;

        $count = $reskip->handle($userId);

        $this->info("Rematched {$count} off-path match(es) (hard-skip off_path).");

        return self::SUCCESS;
    }
}
