<?php

namespace App\Support;

use App\Models\Industry;
use App\Models\SubIndustry;

/**
 * Resolve staff listing search into taxonomy family keys + title needles.
 * Lets EN terms like "nursing" hit DE Pflege listings via catalog + taxonomy.
 */
final class ResolveListingSearch
{
    /**
     * @return array{
     *     term: string,
     *     familyKeys: list<string>,
     *     labels: list<string>,
     *     titleNeedles: list<string>,
     *     categoryValues: list<string>
     * }
     */
    public function handle(string $raw): array
    {
        $term = trim($raw);
        $normalized = PositionTitleMatch::normalizeLabel($term) ?? '';

        if ($term === '' || $normalized === '') {
            return [
                'term' => $term,
                'familyKeys' => [],
                'labels' => [],
                'titleNeedles' => [],
                'categoryValues' => [],
            ];
        }

        $familyKeys = [];

        $direct = IndustryTaxonomy::knownFamilyKey($normalized);
        if ($direct !== null) {
            $familyKeys[] = $direct;
        }

        $detected = IndustryTaxonomy::detectFamilyInText($normalized);
        if ($detected !== null) {
            $familyKeys[] = $detected;
        }

        foreach ($this->familiesMatchingTerm($normalized) as $key) {
            $familyKeys[] = $key;
        }

        foreach ($this->familiesFromCatalog($normalized) as $key) {
            $familyKeys[] = $key;
        }

        $familyKeys = array_values(array_unique($familyKeys));
        if ($familyKeys !== []) {
            $familyKeys = IndustryTaxonomy::compatibleFamilyKeys($familyKeys);
        }

        $taxonomyLabels = IndustryTaxonomy::labelsForFamilyKeys($familyKeys);
        $displayLabels = $this->displayLabelsForFamilyKeys($familyKeys);

        $titleNeedles = [];
        foreach ([...$familyKeys, ...$taxonomyLabels, ...$displayLabels] as $label) {
            $label = mb_strtolower(trim((string) $label));
            if ($label === '' || str_contains($label, '_') || mb_strlen($label) < 3) {
                continue;
            }
            $titleNeedles[] = $label;
        }
        $titleNeedles = array_values(array_unique($titleNeedles));

        $categoryValues = array_values(array_unique([
            ...$familyKeys,
            ...$taxonomyLabels,
        ]));

        return [
            'term' => $term,
            'familyKeys' => $familyKeys,
            'labels' => $displayLabels,
            'titleNeedles' => $titleNeedles,
            'categoryValues' => $categoryValues,
        ];
    }

    /**
     * @return list<string>
     */
    private function familiesMatchingTerm(string $normalized): array
    {
        $keys = [];

        foreach (IndustryTaxonomy::knownFamilyKeys() as $familyKey) {
            $labels = IndustryTaxonomy::labelsForFamilyKeys([$familyKey]);
            foreach ([$familyKey, ...$labels] as $label) {
                $label = mb_strtolower(trim((string) $label));
                if ($label === '' || mb_strlen($label) < 3) {
                    continue;
                }
                if (str_contains($label, $normalized) || str_contains($normalized, $label)) {
                    $keys[] = $familyKey;
                    break;
                }
            }
        }

        return $keys;
    }

    /**
     * @return list<string>
     */
    private function familiesFromCatalog(string $normalized): array
    {
        $like = '%'.$normalized.'%';
        $keys = [];

        $industries = Industry::query()
            ->active()
            ->where(function ($query) use ($like): void {
                $query->whereRaw('LOWER(slug) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(label_en) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(label_de) LIKE ?', [$like]);
            })
            ->get(['slug']);

        foreach ($industries as $industry) {
            $slug = mb_strtolower(trim((string) $industry->slug));
            $keys[] = IndustryTaxonomy::knownFamilyKey($slug) ?? $slug;
        }

        $subs = SubIndustry::query()
            ->active()
            ->where(function ($query) use ($like): void {
                $query->whereRaw('LOWER(slug) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(label_en) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(label_de) LIKE ?', [$like]);
            })
            ->with(['industry:id,slug'])
            ->get();

        foreach ($subs as $sub) {
            $parentSlug = mb_strtolower(trim((string) ($sub->industry?->slug ?? '')));
            if ($parentSlug === '') {
                continue;
            }
            $keys[] = IndustryTaxonomy::knownFamilyKey($parentSlug) ?? $parentSlug;
        }

        return $keys;
    }

    /**
     * @param  list<string>  $familyKeys
     * @return list<string>
     */
    private function displayLabelsForFamilyKeys(array $familyKeys): array
    {
        if ($familyKeys === []) {
            return [];
        }

        $rows = Industry::query()
            ->active()
            ->whereIn('slug', $familyKeys)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['slug', 'label_en', 'label_de']);

        $bySlug = [];
        foreach ($rows as $row) {
            $bySlug[$row->slug] = $row;
        }

        $labels = [];
        foreach ($familyKeys as $key) {
            $row = $bySlug[$key] ?? null;
            if ($row !== null) {
                $label = trim((string) ($row->label_en ?: $row->label_de ?: $key));
                if ($label !== '') {
                    $labels[] = $label;
                }

                continue;
            }
            $labels[] = $key;
        }

        return array_values(array_unique($labels));
    }
}
