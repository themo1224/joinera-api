<?php

namespace App\Console\Commands;

use App\Services\SkipMatchesMissingCompanyApplyUrl;
use Illuminate\Console\Command;

class SkipMatchesMissingCompanyApplyUrlCommand extends Command
{
    protected $signature = 'matches:skip-missing-company-apply-url {--user= : Limit to one candidate user id}';

    protected $description = 'Hard-skip proposed/review matches that have no usable company apply URL';

    public function handle(SkipMatchesMissingCompanyApplyUrl $skip): int
    {
        $userOption = $this->option('user');
        $userId = is_numeric($userOption) ? (int) $userOption : null;

        $count = $skip->handle($userId);

        $this->info("Hard-skipped {$count} match(es) missing a usable company apply URL.");

        return self::SUCCESS;
    }
}
