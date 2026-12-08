<?php

namespace App\Services;

use App\Models\Listing;
use App\Models\Profile;
use App\Support\IndustryTaxonomy;
use App\Support\ListingLocation;
use App\Support\OccupationGoalMatch;
use App\Support\PositionTitleMatch;

class EvaluateMatchSoftSignals
{
    public function __construct(
        private readonly ListingLocation $listingLocation = new ListingLocation,
    ) {
    }

    /**
     * @return array{soft_signals: ?array<string, mixed>, has_soft_mismatch: bool}
     */
    public function handle(Profile $profile, Listing $listing): array
    {
        $signals = [];

        $positionSignal = $this->positionSignal($profile, $listing);
        if ($positionSignal !== null) {
            $signals['position'] = $positionSignal;
        }

        $industrySignal = $this->industrySignal($profile, $listing);
        if ($industrySignal !== null) {
            $signals['industry'] = $industrySignal;
        }

        $locationSignal = $this->locationSignal($profile, $listing);
        if ($locationSignal !== null) {
            $signals['location'] = $locationSignal;
        }

        if ($signals === []) {
            return [
                'soft_signals' => null,
                'has_soft_mismatch' => false,
            ];
        }

        $positionQuality = is_array($positionSignal) ? ($positionSignal['quality'] ?? null) : null;
        $hasOccupation = is_array($positionSignal) && filled($positionSignal['preferred_occupation'] ?? null);
        $summary = $this->summaryReason($signals);

        if ($summary !== null) {
            $signals['summary'] = $summary;
        }

        return [
            'soft_signals' => $signals,
            'has_soft_mismatch' => $hasOccupation && in_array($positionQuality, ['none', 'adjacent'], true),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function positionSignal(Profile $profile, Listing $listing): ?array
    {
        $occupation = PositionTitleMatch::normalizeLabel($profile->preferred_occupation ?? null);
        if ($occupation === null) {
            return null;
        }

        $goal = OccupationGoalMatch::evaluate(
            is_string($profile->preferred_occupation) ? $profile->preferred_occupation : null,
            is_string($listing->title) ? $listing->title : null,
        );

        $quality = $goal['quality'] ?? 'none';

        return [
            'mismatch' => in_array($quality, ['none', 'adjacent'], true),
            'quality' => $quality,
            'preferred_occupation' => $occupation,
            'preferred_family' => $goal['preferred_family'],
            'title_family' => $goal['title_family'],
            'listing_title' => is_string($listing->title) ? trim($listing->title) : null,
            'reason' => $goal['reason'] ?? 'title_no_overlap',
            'summary' => $goal['summary'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function industrySignal(Profile $profile, Listing $listing): ?array
    {
        $profileFamilies = [];
        foreach ($profile->industryList() as $label) {
            $normalized = $this->normalizeLabel($label);
            if ($normalized === null) {
                continue;
            }
            $family = IndustryTaxonomy::familyKey($normalized);
            if ($family !== null) {
                $profileFamilies[] = $family;
            }
        }
        $profileFamilies = array_values(array_unique($profileFamilies));

        $category = $this->normalizeLabel($listing->category ?? null);
        if ($profileFamilies === [] || $category === null) {
            return null;
        }

        $categoryFamily = IndustryTaxonomy::familyKey($category);
        $compatible = false;
        if ($categoryFamily !== null) {
            foreach ($profileFamilies as $profileFamily) {
                if (IndustryTaxonomy::familiesCompatible($profileFamily, $categoryFamily)) {
                    $compatible = true;
                    break;
                }
            }
        }

        if (! $compatible) {
            return null;
        }

        return [
            'mismatch' => false,
            'fit' => 'family_match',
            'family' => $categoryFamily,
            'profile_industries' => $profileFamilies,
            'listing_category' => is_string($listing->category) ? trim($listing->category) : null,
            'reason' => 'industry_family_match',
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function locationSignal(Profile $profile, Listing $listing): ?array
    {
        $profileCities = $profile->cityList();
        if ($profileCities === []) {
            $residence = is_string($profile->residence_city) ? trim($profile->residence_city) : '';
            if ($residence !== '') {
                $profileCities = [$residence];
            }
        }

        if ($profileCities === []) {
            return null;
        }

        $listingCity = is_string($listing->city) ? $listing->city : null;
        $match = $this->listingLocation->citiesMatchAny($profileCities, $listingCity);
        if ($match === null) {
            return [
                'mismatch' => false,
                'fit' => 'unknown',
                'reason' => 'location_inconclusive',
                'summary' => 'Listing city missing or inconclusive',
            ];
        }

        if ($match) {
            return [
                'mismatch' => false,
                'fit' => 'city_match',
                'reason' => 'location_city_match',
                'summary' => 'City matches candidate preference',
            ];
        }

        $willing = $profile->willing_to_relocate === true;

        return [
            'mismatch' => ! $willing,
            'fit' => $willing ? 'relocate_ok' : 'city_mismatch',
            'reason' => $willing ? 'location_relocate_ok' : 'location_city_mismatch',
            'summary' => $willing
                ? 'Different city; candidate willing to relocate'
                : 'Different city than candidate preference',
        ];
    }

    /**
     * @param  array<string, mixed>  $signals
     */
    private function summaryReason(array $signals): ?string
    {
        $position = is_array($signals['position'] ?? null) ? $signals['position'] : null;
        if (is_string($position['summary'] ?? null) && $position['summary'] !== '') {
            $parts = [(string) $position['summary']];
            $location = is_array($signals['location'] ?? null) ? $signals['location'] : null;
            if (is_string($location['summary'] ?? null) && ($location['fit'] ?? null) === 'city_match') {
                $parts[] = (string) $location['summary'];
            } elseif (is_string($location['summary'] ?? null) && ($location['mismatch'] ?? false) === true) {
                $parts[] = (string) $location['summary'];
            }

            return implode(' · ', $parts);
        }

        return null;
    }

    private function normalizeLabel(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim(mb_strtolower($value));
        if ($trimmed === '') {
            return null;
        }

        return $trimmed;
    }
}
