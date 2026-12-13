<?php

namespace App\Console\Commands;

use App\Enums\MatchStatus;
use App\Models\Application;
use App\Models\CandidateListingMatch;
use App\Models\Listing;
use App\Support\IndustryTaxonomy;
use Illuminate\Console\Command;

class OnPathMetricsCommand extends Command
{
    protected $signature = 'metrics:on-path';

    protected $description = 'Print on-path percentages for listings, proposed matches, and applications';

    public function handle(): int
    {
        $listingsTotal = Listing::query()->count();
        $listingsOnPath = 0;
        Listing::query()->orderBy('id')->chunkById(200, function ($listings) use (&$listingsOnPath): void {
            foreach ($listings as $listing) {
                if (IndustryTaxonomy::isOnPathListing(
                    is_string($listing->title) ? $listing->title : null,
                    is_string($listing->category) ? $listing->category : null,
                )) {
                    $listingsOnPath++;
                }
            }
        });

        $proposedTotal = CandidateListingMatch::query()
            ->whereIn('status', [MatchStatus::Proposed, MatchStatus::Review])
            ->count();
        $proposedOnPath = 0;
        CandidateListingMatch::query()
            ->whereIn('status', [MatchStatus::Proposed, MatchStatus::Review])
            ->with('listing')
            ->orderBy('id')
            ->chunkById(200, function ($matches) use (&$proposedOnPath): void {
                foreach ($matches as $match) {
                    $listing = $match->listing;
                    if ($listing === null) {
                        continue;
                    }
                    if (IndustryTaxonomy::isOnPathListing(
                        is_string($listing->title) ? $listing->title : null,
                        is_string($listing->category) ? $listing->category : null,
                    )) {
                        $proposedOnPath++;
                    }
                }
            });

        $appsTotal = Application::query()->count();
        $appsOnPath = 0;
        Application::query()
            ->with('listing')
            ->orderBy('id')
            ->chunkById(200, function ($apps) use (&$appsOnPath): void {
                foreach ($apps as $app) {
                    $listing = $app->listing;
                    if ($listing === null) {
                        continue;
                    }
                    if (IndustryTaxonomy::isOnPathListing(
                        is_string($listing->title) ? $listing->title : null,
                        is_string($listing->category) ? $listing->category : null,
                    )) {
                        $appsOnPath++;
                    }
                }
            });

        $this->table(
            ['metric', 'on_path', 'total', 'pct'],
            [
                ['listings_on_path_pct', $listingsOnPath, $listingsTotal, $this->pct($listingsOnPath, $listingsTotal)],
                ['proposed_on_path_pct', $proposedOnPath, $proposedTotal, $this->pct($proposedOnPath, $proposedTotal)],
                ['apps_on_path_pct', $appsOnPath, $appsTotal, $this->pct($appsOnPath, $appsTotal)],
            ],
        );

        return self::SUCCESS;
    }

    private function pct(int $part, int $total): string
    {
        if ($total === 0) {
            return 'n/a';
        }

        return number_format(100 * $part / $total, 1).'%';
    }
}
