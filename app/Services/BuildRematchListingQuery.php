<?php

namespace App\Services;

use App\Models\CandidateListingMatch;
use App\Models\Listing;
use App\Models\Profile;
use App\Support\IndustryTaxonomy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class BuildRematchListingQuery
{
    /**
     * Columns required for hard/soft evaluation during rematch upsert.
     * Application create reloads listing via relation when needed.
     *
     * @var list<string>
     */
    public const SELECT_COLUMNS = [
        'id',
        'source',
        'kind',
        'title',
        'company',
        'category',
        'country',
        'url',
        'apply_url',
        'education_requirement',
        'language_requirement',
    ];

    /**
     * When the prefilter is on, new scans are DE-compatible and industry-compatible.
     * Existing match rows for $userId are always included so prior skips refresh.
     *
     * @return Builder<Listing>
     */
    public function handle(?Profile $profile = null, ?int $userId = null): Builder
    {
        $query = Listing::query()
            ->select(self::SELECT_COLUMNS)
            ->orderBy('id');

        if (! (bool) config('joinera.match.rematch_listing_prefilter', true)) {
            return $query;
        }

        $query->where(function (Builder $outer) use ($profile, $userId): void {
            $outer->where(function (Builder $prefiltered) use ($profile): void {
                $this->applyGermanyPrefilter($prefiltered);
                if ($profile !== null) {
                    $this->applyIndustryPrefilter($prefiltered, $profile);
                }
            });

            if ($userId !== null) {
                $outer->orWhereIn('id', function (QueryBuilder $sub) use ($userId): void {
                    $sub->select('listing_id')
                        ->from((new CandidateListingMatch)->getTable())
                        ->where('user_id', $userId);
                });
            }
        });

        return $query;
    }

    /**
     * @param  Builder<Listing>  $query
     */
    private function applyGermanyPrefilter(Builder $query): void
    {
        // Sargable: listings.country is stored uppercase (UpsertListing::nullableCountry).
        // Null and blank stay in — unknown country is not a Germany hard-fail.
        $query->where(function (Builder $inner): void {
            $inner->whereNull('country')
                ->orWhere('country', '')
                ->orWhere('country', 'DE');
        });
    }

    /**
     * Keep listings that hard-rules industry would still pass:
     * blank/null category (Staff Review for unclear industry), or a category
     * whose family is compatible — including the rest of the same ladder.
     * Empty profile industry list currently always passes industry — do not category-filter.
     *
     * @param  Builder<Listing>  $query
     */
    private function applyIndustryPrefilter(Builder $query, Profile $profile): void
    {
        $familyKeys = [];
        foreach ($profile->industryList() as $label) {
            if (! is_string($label)) {
                continue;
            }
            $normalized = mb_strtolower(trim($label));
            if ($normalized === '') {
                continue;
            }
            $family = IndustryTaxonomy::familyKey($normalized);
            if ($family !== null) {
                $familyKeys[] = $family;
            }
        }

        $familyKeys = array_values(array_unique($familyKeys));

        if ($familyKeys === []) {
            return;
        }

        $familyKeys = IndustryTaxonomy::compatibleFamilyKeys($familyKeys);
        $labels = IndustryTaxonomy::labelsForFamilyKeys($familyKeys);

        $query->where(function (Builder $inner) use ($labels): void {
            $inner->whereNull('category')
                ->orWhereRaw("TRIM(category) = ''");

            if ($labels === []) {
                return;
            }

            $placeholders = implode(', ', array_fill(0, count($labels), '?'));
            $inner->orWhereRaw('LOWER(TRIM(category)) IN ('.$placeholders.')', $labels);
        });
    }
}
