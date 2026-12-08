<?php

namespace Tests\Unit;

use App\Enums\MatchHardSkipReason;
use App\Models\Listing;
use App\Models\Profile;
use App\Services\EvaluateMatchHardRules;
use Tests\Fixtures\Match\HardRuleListings;
use Tests\TestCase;

class EvaluateMatchHardRulesTest extends TestCase
{
    public function test_pass_all_hard_rules(): void
    {
        $result = $this->evaluate(
            $this->profile(industry: 'IT'),
            HardRuleListings::make('passAll'),
        );

        $this->assertTrue($result['eligible']);
        $this->assertNull($result['hard_skip_reason']);
    }

    public function test_industry_mismatch_fails_c(): void
    {
        $result = $this->evaluate(
            $this->profile(industry: 'IT'),
            HardRuleListings::make('industryMismatch'),
        );

        $this->assertFalse($result['eligible']);
        $this->assertSame(MatchHardSkipReason::Industry, $result['hard_skip_reason']);
    }

    public function test_unknown_listing_category_does_not_fail_c(): void
    {
        $result = $this->evaluate(
            $this->profile(industry: 'IT'),
            HardRuleListings::make('categoryUnknown'),
        );

        $this->assertTrue($result['eligible']);
        $this->assertNull($result['hard_skip_reason']);
    }

    public function test_industry_match_is_case_insensitive(): void
    {
        $result = $this->evaluate(
            $this->profile(industry: 'it'),
            HardRuleListings::make('passAll'),
        );

        $this->assertTrue($result['eligible']);
        $this->assertNull($result['hard_skip_reason']);
    }

    public function test_industry_matches_when_listing_category_in_profile_list(): void
    {
        $result = $this->evaluate(
            $this->profile(industry: ['Nursing', 'IT']),
            HardRuleListings::make('passAll'),
        );

        $this->assertTrue($result['eligible']);
        $this->assertNull($result['hard_skip_reason']);
    }

    public function test_industry_synonym_matches_same_family(): void
    {
        $listing = HardRuleListings::make('passAll');
        $listing->category = 'Pflegefachkraft';

        $result = $this->evaluate(
            $this->profile(industry: 'Altenpflegerin'),
            $listing,
        );

        $this->assertTrue($result['eligible']);
        $this->assertNull($result['hard_skip_reason']);
    }

    public function test_specialization_slug_matches_family(): void
    {
        $listing = HardRuleListings::make('passAll');
        $listing->category = 'Altenpfleger';

        $result = $this->evaluate(
            $this->profile(industry: 'altenpflege'),
            $listing,
        );

        $this->assertTrue($result['eligible']);
        $this->assertNull($result['hard_skip_reason']);
    }

    public function test_industry_different_families_still_fail(): void
    {
        $listing = HardRuleListings::make('passAll');
        $listing->category = 'MFA';

        $result = $this->evaluate(
            $this->profile(industry: 'Altenpflegerin'),
            $listing,
        );

        $this->assertFalse($result['eligible']);
        $this->assertSame(MatchHardSkipReason::Industry, $result['hard_skip_reason']);
    }

    public function test_non_germany_fails_e(): void
    {
        $result = $this->evaluate(
            $this->profile(industry: 'IT'),
            HardRuleListings::make('notGermany'),
        );

        $this->assertFalse($result['eligible']);
        $this->assertSame(MatchHardSkipReason::NotGermany, $result['hard_skip_reason']);
    }

    public function test_education_below_requirement_fails_d(): void
    {
        $result = $this->evaluate(
            $this->profile(industry: 'IT', education: 'Mittlere Reife'),
            HardRuleListings::make('requiresAbitur'),
        );

        $this->assertFalse($result['eligible']);
        $this->assertSame(MatchHardSkipReason::Education, $result['hard_skip_reason']);
    }

    public function test_missing_candidate_education_fails_d_when_required(): void
    {
        $result = $this->evaluate(
            $this->profile(industry: 'IT', education: null),
            HardRuleListings::make('requiresAbitur'),
        );

        $this->assertFalse($result['eligible']);
        $this->assertSame(MatchHardSkipReason::Education, $result['hard_skip_reason']);
    }

    public function test_higher_education_satisfies_lower_requirement(): void
    {
        $result = $this->evaluate(
            $this->profile(industry: 'IT', education: 'Abitur'),
            HardRuleListings::make('requiresHauptschule'),
        );

        $this->assertTrue($result['eligible']);
        $this->assertNull($result['hard_skip_reason']);
    }

    public function test_no_education_requirement_passes_d(): void
    {
        $result = $this->evaluate(
            $this->profile(industry: 'IT', education: null),
            HardRuleListings::make('noEducationReq'),
        );

        $this->assertTrue($result['eligible']);
        $this->assertNull($result['hard_skip_reason']);
    }

    public function test_beliebig_education_requirement_passes_like_null(): void
    {
        $listing = HardRuleListings::make('noEducationReq');
        $listing->education_requirement = 'beliebig';

        $result = $this->evaluate(
            $this->profile(industry: 'IT', education: null),
            $listing,
        );

        $this->assertTrue($result['eligible']);
        $this->assertNull($result['hard_skip_reason']);
    }

    public function test_master_satisfies_fachabitur_requirement(): void
    {
        $listing = HardRuleListings::make('requiresAbitur');
        $listing->education_requirement = 'Fachabitur';

        $result = $this->evaluate(
            $this->profile(industry: 'IT', education: 'Master'),
            $listing,
        );

        $this->assertTrue($result['eligible']);
        $this->assertNull($result['hard_skip_reason']);
    }

    public function test_language_and_city_do_not_hard_skip(): void
    {
        $profile = $this->profile(
            industry: 'IT',
            city: 'Munich',
            language: 'fa',
        );
        $listing = HardRuleListings::make('passAll');
        $listing->city = 'Berlin';
        $listing->language_requirement = 'de C1';

        $result = $this->evaluate($profile, $listing);

        $this->assertTrue($result['eligible']);
        $this->assertNull($result['hard_skip_reason']);
    }

    public function test_first_failure_is_industry_before_germany(): void
    {
        $listing = HardRuleListings::make('notGermany');
        $listing->category = 'Nursing';

        $result = $this->evaluate(
            $this->profile(industry: 'IT'),
            $listing,
        );

        $this->assertFalse($result['eligible']);
        $this->assertSame(MatchHardSkipReason::Industry, $result['hard_skip_reason']);
    }

    public function test_missing_company_apply_url_fails(): void
    {
        $listing = HardRuleListings::make('passAll');
        $listing->apply_url = null;
        $listing->url = 'https://www.azubiyo.de/stellenanzeigen/hard-rule-missing/';
        $listing->source = 'azubiyo';

        $result = $this->evaluate(
            $this->profile(industry: 'IT'),
            $listing,
        );

        $this->assertFalse($result['eligible']);
        $this->assertSame(MatchHardSkipReason::MissingCompanyApplyUrl, $result['hard_skip_reason']);
    }

    public function test_weak_company_apply_url_fails(): void
    {
        $listing = HardRuleListings::make('passAll');
        $listing->apply_url = 'https://www.employer.example.test/';
        $listing->source = 'arbeitsagentur.de';

        $result = $this->evaluate(
            $this->profile(industry: 'IT'),
            $listing,
        );

        $this->assertFalse($result['eligible']);
        $this->assertSame(MatchHardSkipReason::MissingCompanyApplyUrl, $result['hard_skip_reason']);
    }

    public function test_dual_study_title_fails_when_profile_wants_ausbildung_only(): void
    {
        $listing = HardRuleListings::make('passAll');
        $listing->kind = 'ausbildung';
        $listing->title = 'Duales Studium Online Marketing (B.A.)';

        $result = $this->evaluate(
            $this->profile(industry: 'IT', desiredPathTypes: ['ausbildung']),
            $listing,
        );

        $this->assertFalse($result['eligible']);
        $this->assertSame(MatchHardSkipReason::PathType, $result['hard_skip_reason']);
    }

    public function test_dual_study_title_passes_when_profile_allows_dual_study(): void
    {
        $listing = HardRuleListings::make('passAll');
        $listing->kind = 'ausbildung';
        $listing->title = 'Duales Studium Online Marketing (B.A.)';

        $result = $this->evaluate(
            $this->profile(industry: 'IT', desiredPathTypes: ['ausbildung', 'dual_study']),
            $listing,
        );

        $this->assertTrue($result['eligible']);
        $this->assertNull($result['hard_skip_reason']);
    }

    public function test_exclusion_keyword_fails_on_title(): void
    {
        $listing = HardRuleListings::make('passAll');
        $listing->title = 'Fachinformatiker Marketing';

        $result = $this->evaluate(
            $this->profile(industry: 'IT', exclusionKeywords: ['marketing']),
            $listing,
        );

        $this->assertFalse($result['eligible']);
        $this->assertSame(MatchHardSkipReason::ExclusionKeyword, $result['hard_skip_reason']);
    }

    public function test_empty_preferred_occupation_does_not_hard_skip(): void
    {
        $listing = HardRuleListings::make('passAll');
        $listing->title = 'Koch in der Systemküche';

        $result = $this->evaluate(
            $this->profile(industry: 'IT', preferredOccupation: null),
            $listing,
        );

        $this->assertTrue($result['eligible']);
        $this->assertNull($result['hard_skip_reason']);
    }

    public function test_occupation_none_overlap_hard_skips(): void
    {
        $listing = HardRuleListings::make('passAll');
        $listing->title = 'Koch in der Systemküche';

        $result = $this->evaluate(
            $this->profile(industry: 'IT', preferredOccupation: 'Full-Stack Entwickler'),
            $listing,
        );

        $this->assertFalse($result['eligible']);
        $this->assertSame(MatchHardSkipReason::Occupation, $result['hard_skip_reason']);
    }

    public function test_occupation_strong_overlap_passes(): void
    {
        $listing = HardRuleListings::make('passAll');
        $listing->title = 'Full-Stack Entwickler (m/w/d)';

        $result = $this->evaluate(
            $this->profile(industry: 'IT', preferredOccupation: 'Full-Stack Entwickler'),
            $listing,
        );

        $this->assertTrue($result['eligible']);
        $this->assertNull($result['hard_skip_reason']);
    }

    public function test_occupation_partial_overlap_passes(): void
    {
        $listing = HardRuleListings::make('passAll');
        $listing->title = 'Fachinformatiker Systemintegration (m/w/d)';

        $result = $this->evaluate(
            $this->profile(industry: 'IT', preferredOccupation: 'Fachinformatiker Anwendungsentwicklung'),
            $listing,
        );

        $this->assertTrue($result['eligible']);
        $this->assertNull($result['hard_skip_reason']);
    }

    public function test_exclusion_keyword_wins_before_occupation(): void
    {
        $listing = HardRuleListings::make('passAll');
        $listing->title = 'Koch Marketing';

        $result = $this->evaluate(
            $this->profile(
                industry: 'IT',
                preferredOccupation: 'Full-Stack Entwickler',
                exclusionKeywords: ['marketing'],
            ),
            $listing,
        );

        $this->assertFalse($result['eligible']);
        $this->assertSame(MatchHardSkipReason::ExclusionKeyword, $result['hard_skip_reason']);
    }

    public function test_industry_unclear_when_category_null_and_profile_has_industries(): void
    {
        $rules = new EvaluateMatchHardRules;
        $unclear = $rules->isIndustryUnclear(
            $this->profile(industry: 'IT'),
            HardRuleListings::make('categoryUnknown'),
        );

        $this->assertTrue($unclear);
    }

    public function test_industry_clear_when_category_null_but_title_matches_pflege_family(): void
    {
        $rules = new EvaluateMatchHardRules;
        $listing = HardRuleListings::make('categoryUnknown');
        $listing->category = null;
        $listing->title = 'Ausbildung zum Pflegefachhelfer (Altenpflege)';

        $unclear = $rules->isIndustryUnclear(
            $this->profile(
                industry: ['krankenhaus', 'altenpflege', 'assistenz_altenpflege'],
                preferredOccupation: 'Pflegefachkraft',
            ),
            $listing,
        );

        $this->assertFalse($unclear);
    }

    /**
     * @return array{eligible: bool, hard_skip_reason: ?MatchHardSkipReason}
     */
    private function evaluate(Profile $profile, Listing $listing): array
    {
        return (new EvaluateMatchHardRules)->handle($profile, $listing);
    }

    /**
     * @param  string|list<string>  $industry
     * @param  string|list<string>  $city
     * @param  list<string>|null  $desiredPathTypes
     * @param  list<string>|null  $exclusionKeywords
     */
    private function profile(
        string|array $industry,
        ?string $education = null,
        string|array $city = 'Berlin',
        string $language = 'de',
        ?array $desiredPathTypes = null,
        ?array $exclusionKeywords = null,
        ?string $preferredOccupation = null,
    ): Profile {
        return Profile::make([
            'industry' => $industry,
            'city' => $city,
            'province' => ['BE'],
            'language' => $language,
            'education' => $education,
            'desired_path' => 'either',
            'desired_path_types' => $desiredPathTypes,
            'exclusion_keywords' => $exclusionKeywords,
            'preferred_occupation' => $preferredOccupation,
        ]);
    }
}
