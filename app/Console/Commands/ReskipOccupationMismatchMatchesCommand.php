<?php

namespace App\Console\Commands;

use App\Services\ReskipOccupationMismatchMatches;
use Illuminate\Console\Command;

class ReskipOccupationMismatchMatchesCommand extends Command
{
    protected $signature = 'matches:reskip-occupation-mismatch {--user= : Limit to one candidate user id}';

    protected $description = 'Hard-skip proposed/review matches with preferred_occupation vs title quality none';

    public function handle(ReskipOccupationMismatchMatches $reskip): int
    {
        $userOption = $this->option('user');
        $userId = is_numeric($userOption) ? (int) $userOption : null;

        $count = $reskip->handle($userId);

        $this->info("Rematched {$count} occupation-mismatch match(es) (hard-skip occupation).");

        return self::SUCCESS;
    }
}
