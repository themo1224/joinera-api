<?php

namespace App\Console\Commands;

use App\Services\BackfillListingCategoryFromTitle;
use App\Services\ReskipOffPathMatches;
use Illuminate\Console\Command;

class BackfillListingCategoryFromTitleCommand extends Command
{
    protected $signature = 'listings:backfill-category-from-title
                            {--limit= : Max listings to update}
                            {--reskip-off-path : After backfill, re-evaluate proposed/review for off_path}';

    protected $description = 'Fill empty listing categories from IndustryTaxonomy title inference';

    public function handle(
        BackfillListingCategoryFromTitle $backfill,
        ReskipOffPathMatches $reskip,
    ): int {
        $limitOption = $this->option('limit');
        $limit = is_numeric($limitOption) ? (int) $limitOption : null;

        $updated = $backfill->handle($limit);
        $this->info("Updated category on {$updated} listing(s).");

        if ($this->option('reskip-off-path')) {
            $count = $reskip->handle(null);
            $this->info("Rematched {$count} off-path match(es) after category backfill.");
        }

        return self::SUCCESS;
    }
}
