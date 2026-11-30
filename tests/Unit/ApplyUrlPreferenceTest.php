<?php

namespace Tests\Unit;

use App\Support\ApplyUrlPreference;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApplyUrlPreferenceTest extends TestCase
{
    #[DataProvider('boardHostProvider')]
    public function test_is_board_host(string $source, string $url, bool $expected): void
    {
        $this->assertSame($expected, ApplyUrlPreference::isBoardHost($source, $url));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function boardHostProvider(): array
    {
        return [
            'azubiyo www' => ['azubiyo', 'https://www.azubiyo.de/stellen/1/bewerben', true],
            'azubiyo bare' => ['azubiyo', 'https://azubiyo.de/bewerben', true],
            'azubiyo company' => ['azubiyo', 'https://karriere.firma.example.test/apply', false],
            'ausbildung board' => ['ausbildung.de', 'https://www.ausbildung.de/stellen/x/apply', true],
            'ausbildung company' => ['ausbildung.de', 'https://sonova.example.test/jobs/1/apply', false],
            'ba board' => ['arbeitsagentur.de', 'https://www.arbeitsagentur.de/jobsuche/stelle/1', true],
            'ba company' => ['arbeitsagentur.de', 'https://jobs.employer.example.test/apply', false],
        ];
    }

    public function test_apply_target_classifies_company_board_missing(): void
    {
        $this->assertSame(
            'company',
            ApplyUrlPreference::applyTarget('azubiyo', 'https://karriere.firma.example.test/apply'),
        );
        $this->assertSame(
            'board',
            ApplyUrlPreference::applyTarget('azubiyo', 'https://www.azubiyo.de/stellen/1/bewerben'),
        );
        $this->assertSame('missing', ApplyUrlPreference::applyTarget('azubiyo', null));
        $this->assertSame('missing', ApplyUrlPreference::applyTarget('azubiyo', '  '));
    }

    public function test_usable_company_apply_url_rejects_board_and_bare_homepage(): void
    {
        $this->assertTrue(ApplyUrlPreference::isUsableCompanyApplyUrl(
            'azubiyo',
            'https://karriere.firma.example.test/jobs/1/apply',
        ));
        $this->assertTrue(ApplyUrlPreference::isUsableCompanyApplyUrl(
            'ausbildung.de',
            'https://dpdhlgroup.avature.net/de_DE/jobs/ApplicationMethods?jobId=1',
        ));

        $this->assertFalse(ApplyUrlPreference::isUsableCompanyApplyUrl(
            'azubiyo',
            'https://www.azubiyo.de/stellen/1/bewerben',
        ));
        $this->assertFalse(ApplyUrlPreference::isUsableCompanyApplyUrl(
            'arbeitsagentur.de',
            'https://www.arbeitsagentur.de/ausbildungssuche/ausbildungsangebot/1',
        ));
        $this->assertFalse(ApplyUrlPreference::isUsableCompanyApplyUrl(
            'arbeitsagentur.de',
            'https://www.sbh-nordost.de/',
        ));
        $this->assertFalse(ApplyUrlPreference::isUsableCompanyApplyUrl(
            'arbeitsagentur.de',
            'https://www.sbh-nordost.de',
        ));
        $this->assertFalse(ApplyUrlPreference::isUsableCompanyApplyUrl(
            'arbeitsagentur.de',
            'https://www.sbh-nordost.de/de',
        ));
        $this->assertFalse(ApplyUrlPreference::isUsableCompanyApplyUrl('azubiyo', null));
        $this->assertTrue(ApplyUrlPreference::isBareHomepage('https://www.employer.de/'));
        $this->assertFalse(ApplyUrlPreference::isBareHomepage('https://www.employer.de/jobs/1'));
        $this->assertTrue(ApplyUrlPreference::isWeakCompanyRoot('https://www.sbh-nordost.de/de'));
        $this->assertFalse(ApplyUrlPreference::isWeakCompanyRoot('https://www.sbh-nordost.de/karriere'));
    }

    public function test_prefer_apply_url_picks_company_over_board(): void
    {
        $chosen = ApplyUrlPreference::preferApplyUrl(
            'azubiyo',
            'https://www.azubiyo.de/stellen/1/bewerben',
            'https://karriere.firma.example.test/bewerben',
        );

        $this->assertSame('https://karriere.firma.example.test/bewerben', $chosen);
    }

    public function test_prefer_apply_url_falls_back_to_board_when_no_company(): void
    {
        $chosen = ApplyUrlPreference::preferApplyUrl(
            'azubiyo',
            'https://www.azubiyo.de/stellen/1/bewerben',
            null,
        );

        $this->assertSame('https://www.azubiyo.de/stellen/1/bewerben', $chosen);
    }

    public function test_prefer_apply_url_returns_null_when_empty(): void
    {
        $this->assertNull(ApplyUrlPreference::preferApplyUrl('azubiyo', null, '', '  '));
    }

    public function test_prefer_strong_company_apply_url_returns_only_real_company_targets(): void
    {
        $this->assertSame(
            'https://karriere.firma.example.test/bewerben',
            ApplyUrlPreference::preferStrongCompanyApplyUrl(
                'azubiyo',
                'https://www.azubiyo.de/stellen/1/bewerben',
                'https://firma.example.test/',
                'https://karriere.firma.example.test/bewerben',
            ),
        );

        $this->assertNull(ApplyUrlPreference::preferStrongCompanyApplyUrl(
            'arbeitsagentur.de',
            'https://www.arbeitsagentur.de/ausbildungssuche/ausbildungsangebot/1',
            'https://firma.example.test/',
            'https://firma.example.test/de',
        ));
    }

    public function test_should_upgrade_from_null_or_board_to_company(): void
    {
        $this->assertTrue(ApplyUrlPreference::shouldUpgradeApplyUrl(
            'azubiyo',
            null,
            'https://karriere.firma.example.test/apply',
        ));

        $this->assertTrue(ApplyUrlPreference::shouldUpgradeApplyUrl(
            'azubiyo',
            'https://www.azubiyo.de/stellen/1/bewerben',
            'https://karriere.firma.example.test/apply',
        ));

        $this->assertFalse(ApplyUrlPreference::shouldUpgradeApplyUrl(
            'azubiyo',
            'https://karriere.firma.example.test/apply',
            'https://www.azubiyo.de/stellen/1/bewerben',
        ));

        $this->assertFalse(ApplyUrlPreference::shouldUpgradeApplyUrl(
            'azubiyo',
            'https://www.azubiyo.de/stellen/1/bewerben',
            null,
        ));

        $this->assertFalse(ApplyUrlPreference::shouldUpgradeApplyUrl(
            'arbeitsagentur.de',
            'https://firma.example.test/karriere',
            'https://firma.example.test/',
        ));
    }

    public function test_company_apply_url_issue_is_specific(): void
    {
        $this->assertSame('missing_company_apply_url', ApplyUrlPreference::companyApplyUrlIssue('azubiyo', null));
        $this->assertSame(
            'board_only_apply_url',
            ApplyUrlPreference::companyApplyUrlIssue('azubiyo', 'https://www.azubiyo.de/stellen/1/bewerben'),
        );
        $this->assertSame(
            'homepage_only_apply_url',
            ApplyUrlPreference::companyApplyUrlIssue('arbeitsagentur.de', 'https://firma.example.test/'),
        );
        $this->assertSame(
            'weak_company_apply_url',
            ApplyUrlPreference::companyApplyUrlIssue('arbeitsagentur.de', 'https://firma.example.test/de'),
        );
        $this->assertNull(
            ApplyUrlPreference::companyApplyUrlIssue('arbeitsagentur.de', 'https://firma.example.test/jobs/apply'),
        );
    }
}
