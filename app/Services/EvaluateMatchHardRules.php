<?php

namespace App\Services;

use App\Enums\MatchHardSkipReason;
use App\Models\Listing;
use App\Models\Profile;
use App\Support\DetectListingPathType;
use App\Support\EducationRequirement;
use App\Support\IndustryTaxonomy;

class EvaluateMatchHardRules
{
    public function __construct(
        private readonly EducationRequirement $educationRequirement = new EducationRequirement,
        private readonly DetectListingPathType $detectPathType = new DetectListingPathType,
    ) {
    }

    /**
     * @return array{eligible: bool, hard_skip_reason: ?MatchHardSkipReason}
     */
    public function handle(Profile $profile, Listing $listing): array
    {
        if ($this->failsIndustry($profile, $listing)) {
            return $this->fail(MatchHardSkipReason::Industry);
        }

        if ($this->failsGermany($listing)) {
            return $this->fail(MatchHardSkipReason::NotGermany);
        }

        if ($this->failsEducation($profile, $listing)) {
            return $this->fail(MatchHardSkipReason::Education);
        }

        if ($this->failsPathType($profile, $listing)) {
            return $this->fail(MatchHardSkipReason::PathType);
        }

        if ($this->failsExclusionKeywords($profile, $listing)) {
            return $this->fail(MatchHardSkipReason::ExclusionKeyword);
        }

        return [
            'eligible' => true,
            'hard_skip_reason' => null,
        ];
    }

    /**
     * Profile has industries but listing category is missing or unmapped → Staff review.
     */
    public function isIndustryUnclear(Profile $profile, Listing $listing): bool
    {
        if ($profile->industryList() === []) {
            return false;
        }

        $category = $this->normalizeLabel($listing->category);
        if ($category === null) {
            return true;
        }

        return IndustryTaxonomy::familyKey($category) === null;
    }

    private function failsIndustry(Profile $profile, Listing $listing): bool
    {
        $industries = [];
        foreach ($profile->industryList() as $label) {
            $normalized = $this->normalizeLabel($label);
            if ($normalized === null) {
                continue;
            }
            $family = IndustryTaxonomy::familyKey($normalized);
            if ($family !== null) {
                $industries[] = $family;
            }
        }

        $category = $this->normalizeLabel($listing->category);

        if ($industries === [] || $category === null) {
            return false;
        }

        $categoryFamily = IndustryTaxonomy::familyKey($category);

        return $categoryFamily === null || ! in_array($categoryFamily, $industries, true);
    }

    private function failsGermany(Listing $listing): bool
    {
        $country = $this->normalizeLabel($listing->country);

        if ($country === null) {
            return false;
        }

        return strtoupper($country) !== 'DE';
    }

    private function failsEducation(Profile $profile, Listing $listing): bool
    {
        return ! $this->educationRequirement->satisfies(
            is_string($profile->education) ? $profile->education : null,
            is_string($listing->education_requirement) ? $listing->education_requirement : null,
        );
    }

    private function failsPathType(Profile $profile, Listing $listing): bool
    {
        $allowed = $profile->desiredPathTypes();
        if ($allowed === []) {
            return false;
        }

        $detected = $this->detectPathType->handle($listing);

        return ! in_array($detected, $allowed, true);
    }

    private function failsExclusionKeywords(Profile $profile, Listing $listing): bool
    {
        $keywords = $profile->exclusionKeywords();
        if ($keywords === []) {
            return false;
        }

        $haystack = mb_strtolower(trim(
            ((string) ($listing->title ?? '')).' '.((string) ($listing->company ?? '')),
        ));
        if ($haystack === '') {
            return false;
        }

        foreach ($keywords as $keyword) {
            $needle = mb_strtolower(trim($keyword));
            if ($needle !== '' && str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeLabel(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        return mb_strtolower($trimmed);
    }

    /**
     * @return array{eligible: bool, hard_skip_reason: MatchHardSkipReason}
     */
    private function fail(MatchHardSkipReason $reason): array
    {
        return [
            'eligible' => false,
            'hard_skip_reason' => $reason,
        ];
    }
}
