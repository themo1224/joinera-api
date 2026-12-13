<?php

namespace App\Services;

use App\Enums\MatchHardSkipReason;
use App\Models\Listing;
use App\Models\Profile;
use App\Support\ApplyUrlPreference;
use App\Support\DetectListingPathType;
use App\Support\EducationRequirement;
use App\Support\IndustryTaxonomy;
use App\Support\ListingLocation;
use App\Support\OccupationGoalMatch;
use App\Support\PositionTitleMatch;

class EvaluateMatchHardRules
{
    public function __construct(
        private readonly EducationRequirement $educationRequirement = new EducationRequirement,
        private readonly DetectListingPathType $detectPathType = new DetectListingPathType,
        private readonly ListingLocation $listingLocation = new ListingLocation,
    ) {
    }

    /**
     * @return array{eligible: bool, hard_skip_reason: ?MatchHardSkipReason}
     */
    public function handle(Profile $profile, Listing $listing): array
    {
        if ($this->failsCompanyApplyUrl($listing)) {
            return $this->fail(MatchHardSkipReason::MissingCompanyApplyUrl);
        }

        if ($this->failsOffPath($listing)) {
            return $this->fail(MatchHardSkipReason::OffPath);
        }

        if ($this->failsIndustry($profile, $listing)) {
            return $this->fail(MatchHardSkipReason::Industry);
        }

        if ($this->failsGermany($listing)) {
            return $this->fail(MatchHardSkipReason::NotGermany);
        }

        if ($this->failsProvince($profile, $listing)) {
            return $this->fail(MatchHardSkipReason::Province);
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

        if ($this->failsOccupation($profile, $listing)) {
            return $this->fail(MatchHardSkipReason::Occupation);
        }

        return [
            'eligible' => true,
            'hard_skip_reason' => null,
        ];
    }

    /**
     * Profile has industries but listing category is missing or unmapped → Staff review.
     * Empty/unmapped category is clear enough when the title already matches the
     * preferred-occupation / industry taxonomy (e.g. Pflegefachhelfer with no category).
     */
    public function isIndustryUnclear(Profile $profile, Listing $listing): bool
    {
        if ($profile->industryList() === []) {
            return false;
        }

        $category = $this->normalizeLabel($listing->category);
        // Only blank categories are "unclear". Non-empty free-text (e.g. IT) is intentional;
        // taxonomy inference fills nulls for Pflege/etc. so clear titles stay Proposed.
        if ($category === null) {
            $title = is_string($listing->title) ? $listing->title : null;

            return ! $this->titleMatchesOccupationFamilies($profile, $title);
        }

        return false;
    }

    private function failsCompanyApplyUrl(Listing $listing): bool
    {
        $url = ApplyUrlPreference::listingApplyUrl(
            is_string($listing->apply_url) ? $listing->apply_url : null,
            is_string($listing->url) ? $listing->url : null,
        );

        return ApplyUrlPreference::companyApplyUrlIssue((string) $listing->source, $url) !== null;
    }

    private function failsOffPath(Listing $listing): bool
    {
        $title = is_string($listing->title) ? $listing->title : null;
        $category = is_string($listing->category) ? $listing->category : null;

        return ! IndustryTaxonomy::isOnPathListing($title, $category);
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
        if ($categoryFamily === null) {
            return true;
        }

        foreach ($industries as $industryFamily) {
            if (IndustryTaxonomy::familiesCompatible($industryFamily, $categoryFamily)) {
                return false;
            }
        }

        return true;
    }

    private function failsGermany(Listing $listing): bool
    {
        $country = $this->normalizeLabel($listing->country);

        if ($country === null) {
            return false;
        }

        return strtoupper($country) !== 'DE';
    }

    /**
     * Empty preferred provinces → all allowed.
     * Unknown listing province (no/unmapped PLZ) → do not hard-skip.
     * willing_to_relocate does not override a non-empty province list.
     */
    private function failsProvince(Profile $profile, Listing $listing): bool
    {
        $preferred = $profile->provinceList();
        if ($preferred === []) {
            return false;
        }

        $city = is_string($listing->city) ? $listing->city : null;

        return ! $this->listingLocation->provinceAllowed($preferred, $city);
    }

    private function failsEducation(Profile $profile, Listing $listing): bool
    {
        $candidate = is_string($profile->education) ? $profile->education : null;

        // Free-text summaries often do not exact-match the DE ladder; fall back to
        // the highest structured education_entries level when the scalar has no rank.
        if ($this->educationRequirement->rank($candidate) === null) {
            $fromEntries = $profile->highestEducationEntryLevel();
            if (is_string($fromEntries) && $fromEntries !== '') {
                $candidate = $fromEntries;
            }
        }

        return ! $this->educationRequirement->satisfies(
            $candidate,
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

    /**
     * Blank preferred_occupation (null, empty, or whitespace) cannot be evaluated
     * and does not hard-skip. Missing Wunschberuf is not an occupation mismatch;
     * soft rank stays on the no-occupation band (base 50), under the default
     * proposed floor unless staff passes includeWeak.
     *
     * When the goal is set, none and adjacent (lower ladder) hard-skip. Strong
     * and partial pass. Same scorer as soft signals — family synonyms do not
     * rescue a lower-ladder title (Pflegefachkraft does not propose Pflegehelfer).
     */
    private function failsOccupation(Profile $profile, Listing $listing): bool
    {
        $occupation = is_string($profile->preferred_occupation) ? $profile->preferred_occupation : null;
        $title = is_string($listing->title) ? $listing->title : null;

        $quality = OccupationGoalMatch::evaluate($occupation, $title)['quality'] ?? null;

        if ($quality === null) {
            return false;
        }

        return in_array($quality, ['none', 'adjacent'], true);
    }

    private function titleMatchesOccupationFamilies(Profile $profile, ?string $title): bool
    {
        $titleNorm = PositionTitleMatch::normalizeLabel($title);
        if ($titleNorm === null || $titleNorm === '') {
            return false;
        }

        $familyKeys = [];

        $occupation = PositionTitleMatch::normalizeLabel(
            is_string($profile->preferred_occupation) ? $profile->preferred_occupation : null,
        );
        if ($occupation !== null) {
            $family = IndustryTaxonomy::familyKey($occupation);
            if (is_string($family) && $family !== '') {
                $familyKeys[] = $family;
                if (str_starts_with($family, 'pflege')) {
                    $familyKeys = [...$familyKeys, 'pflegefachkraft', 'pflegeassistent', 'pflegehelfer'];
                }
            }
        }

        foreach ($profile->industryList() as $industry) {
            $normalized = $this->normalizeLabel($industry);
            if ($normalized === null) {
                continue;
            }
            $family = IndustryTaxonomy::familyKey($normalized);
            if (is_string($family) && $family !== '') {
                $familyKeys[] = $family;
            }
        }

        $familyKeys = array_values(array_unique($familyKeys));
        if ($familyKeys === []) {
            return false;
        }

        foreach (IndustryTaxonomy::labelsForFamilyKeys($familyKeys) as $label) {
            $label = mb_strtolower(trim($label));
            if (mb_strlen($label) < 4) {
                continue;
            }
            if (str_contains($titleNorm, $label)) {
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
