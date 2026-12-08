<?php

namespace App\Services;

use App\Models\Listing;
use App\Support\IndustryTaxonomy;

/**
 * One-shot / rematch helper: fill null listing categories from taxonomy title inference.
 */
class BackfillListingCategoryFromTitle
{
    public function handle(?int $limit = null): int
    {
        $updated = 0;
        $query = Listing::query()
            ->where(function ($inner): void {
                $inner->whereNull('category')->orWhere('category', '');
            })
            ->orderBy('id');

        if ($limit !== null) {
            $query->limit(max(1, $limit));
        }

        $query->chunkById(200, function ($listings) use (&$updated): void {
            foreach ($listings as $listing) {
                /** @var Listing $listing */
                $inferred = IndustryTaxonomy::inferCategoryFromTitle(
                    is_string($listing->title) ? $listing->title : null,
                );
                if ($inferred === null) {
                    continue;
                }
                $listing->category = $inferred;
                $listing->save();
                $updated++;
            }
        });

        return $updated;
    }
}
