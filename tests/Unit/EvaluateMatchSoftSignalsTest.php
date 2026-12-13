<?php

namespace Tests\Unit;

use App\Models\Listing;
use App\Models\Profile;
use App\Services\EvaluateMatchSoftSignals;
use Tests\Fixtures\Match\SoftRuleListings;
use Tests\TestCase;

class EvaluateMatchSoftSignalsTest extends TestCase
{
    public function test_strong_title_match_and_industry_family(): void
    {
        $result = $this->evaluate(
            $this->profile(occupation: 'Full-Stack Entwickler', industry: 'IT'),
            SoftRuleListings::make('titleFullStack'),
        );

        $this->assertFalse($result['has_soft_mismatch']);
        $this->assertSame('strong', $result['soft_signals']['position']['quality']);
        $this->assertContains($result['soft_signals']['position']['reason'], [
            'title_strong_match',
            'occupation_family_match',
        ]);
        $this->assertSame('family_match', $result['soft_signals']['industry']['fit']);
        $this->assertSame('it', $result['soft_signals']['industry']['family']);
        $this->assertArrayNotHasKey('language_level', $result['soft_signals']);
        $this->assertSame('city_match', $result['soft_signals']['location']['fit']);
    }

    public function test_partial_title_token_overlap(): void
    {
        $result = $this->evaluate(
            $this->profile(occupation: 'Elektroniker', industry: 'elektriker'),
            SoftRuleListings::make('titleElektriker'),
        );

        $this->assertFalse($result['has_soft_mismatch']);
        $this->assertContains($result['soft_signals']['position']['quality'], ['strong', 'partial']);
        $this->assertNotSame('none', $result['soft_signals']['position']['quality']);
    }

    public function test_no_title_overlap_flags_soft_mismatch(): void
    {
        $result = $this->evaluate(
            $this->profile(occupation: 'Full-Stack Entwickler', industry: 'IT'),
            SoftRuleListings::make('titleUnrelated'),
        );

        $this->assertTrue($result['has_soft_mismatch']);
        $this->assertSame('none', $result['soft_signals']['position']['quality']);
        $this->assertSame('title_no_overlap', $result['soft_signals']['position']['reason']);
        $this->assertTrue($result['soft_signals']['position']['mismatch']);
    }

    public function test_empty_occupation_skips_position_signal(): void
    {
        $result = $this->evaluate(
            $this->profile(occupation: null, industry: 'IT'),
            SoftRuleListings::make('titleFullStack'),
        );

        $this->assertFalse($result['has_soft_mismatch']);
        $this->assertArrayNotHasKey('position', $result['soft_signals'] ?? []);
        $this->assertSame('family_match', $result['soft_signals']['industry']['fit']);
    }

    public function test_whitespace_occupation_skips_position_signal(): void
    {
        $result = $this->evaluate(
            $this->profile(occupation: '   ', industry: 'IT'),
            SoftRuleListings::make('titleFullStack'),
        );

        $this->assertFalse($result['has_soft_mismatch']);
        $this->assertArrayNotHasKey('position', $result['soft_signals'] ?? []);
    }

    public function test_language_ignored_but_city_emits_location_signal(): void
    {
        $profile = Profile::make([
            'industry' => 'IT',
            'preferred_occupation' => 'Full-Stack Entwickler',
            'language' => 'fa',
            'city' => 'Munich',
            'province' => 'BY',
            'willing_to_relocate' => false,
        ]);
        $listing = SoftRuleListings::make('titleFullStack');
        $listing->city = 'Hamburg';
        $listing->language_requirement = 'de C1';

        $result = $this->evaluate($profile, $listing);

        $this->assertFalse($result['has_soft_mismatch']);
        $this->assertSame('strong', $result['soft_signals']['position']['quality']);
        $this->assertArrayNotHasKey('language_level', $result['soft_signals']);
        $this->assertSame('city_mismatch', $result['soft_signals']['location']['fit']);
    }

    public function test_pflegehelfer_is_adjacent_soft_mismatch_for_fachkraft_goal(): void
    {
        $result = $this->evaluate(
            $this->profile(occupation: 'Pflegefachkraft', industry: 'pflegefachkraft'),
            SoftRuleListings::make('titlePflegehelfer'),
        );

        $this->assertTrue($result['has_soft_mismatch']);
        $this->assertSame('adjacent', $result['soft_signals']['position']['quality']);
        $this->assertSame('adjacent_ladder_below_goal', $result['soft_signals']['position']['reason']);
    }

    public function test_no_category_skips_industry_signal(): void
    {
        $result = $this->evaluate(
            $this->profile(occupation: 'Full-Stack Entwickler', industry: 'IT'),
            SoftRuleListings::make('noCategory'),
        );

        $this->assertFalse($result['has_soft_mismatch']);
        $this->assertSame('strong', $result['soft_signals']['position']['quality']);
        $this->assertArrayNotHasKey('industry', $result['soft_signals']);
    }

    public function test_ausbildung_title_and_pflege_industry(): void
    {
        $result = $this->evaluate(
            $this->profile(occupation: 'Pflegefachkraft', industry: 'pflegefachkraft'),
            SoftRuleListings::make('titlePflegefachkraft'),
        );

        $this->assertFalse($result['has_soft_mismatch']);
        $this->assertSame('strong', $result['soft_signals']['position']['quality']);
        $this->assertSame('pflegefachkraft', $result['soft_signals']['industry']['family']);
    }

    /**
     * @return array{soft_signals: ?array<string, mixed>, has_soft_mismatch: bool}
     */
    private function evaluate(Profile $profile, Listing $listing): array
    {
        return (new EvaluateMatchSoftSignals)->handle($profile, $listing);
    }

    private function profile(?string $occupation, string $industry = 'IT'): Profile
    {
        return Profile::make([
            'industry' => $industry,
            'preferred_occupation' => $occupation,
            'language' => 'de',
            'city' => 'Berlin',
            'province' => 'BE',
        ]);
    }
}
