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
        $this->assertSame(
            'weak_company_apply_url',
            ApplyUrlPreference::companyApplyUrlIssue(
                'azubiyo',
                'https://www.ist-hochschule.de/dualer-bachelor-online-marketing-und-marketingmanagement?wid=16&wdid=459',
            ),
        );
        $this->assertTrue(ApplyUrlPreference::isDualStudyMarketingLanding(
            'https://www.ist-hochschule.de/dualer-bachelor-kommunikation-und-medienmanagement?wid=16&wdid=459',
        ));
        $this->assertFalse(ApplyUrlPreference::isDualStudyMarketingLanding(
            'https://www.ist-hochschule.de/karriere/bewerbung',
        ));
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

    public function test_successfactors_careers_home_is_rejected(): void
    {
        $home = 'https://career55.sapsf.eu/careers?company=helmag';
        $job = 'https://career5.successfactors.eu/career?company=tchibogmbhP&career_job_req_id=59226';
        $rmkJob = 'https://jobs.helmag.com/job/Hamburg-Ausbildung-Koch-%28mwd%29-20097/1364636055/';

        $this->assertTrue(ApplyUrlPreference::isSuccessFactorsCareersHome($home));
        $this->assertFalse(ApplyUrlPreference::isSuccessFactorsCareersHome($job));
        $this->assertFalse(ApplyUrlPreference::isSuccessFactorsCareersHome($rmkJob));
        $this->assertSame('weak_company_apply_url', ApplyUrlPreference::companyApplyUrlIssue('ausbildung.de', $home));
        $this->assertNull(ApplyUrlPreference::companyApplyUrlIssue('ausbildung.de', $job));
        $this->assertNull(ApplyUrlPreference::companyApplyUrlIssue('ausbildung.de', $rmkJob));
    }

    public function test_info_or_policy_decoy_apply_urls_are_rejected(): void
    {
        $tarif = 'https://www.arbeitsagentur.de/bakarriere/tarifvertrag#Nachwuchskraefte';
        $video = 'https://www.arbeitsagentur.de/ba-karriere/bewerbungsportal-erklaervideo';
        $recruiting = 'https://recruiting.arbeitsagentur.de/ba-karriere/stellensuche/index.html#/posting/56470094';

        $this->assertTrue(ApplyUrlPreference::isInfoOrPolicyDecoyApplyUrl($tarif));
        $this->assertTrue(ApplyUrlPreference::isInfoOrPolicyDecoyApplyUrl($video));
        $this->assertFalse(ApplyUrlPreference::isInfoOrPolicyDecoyApplyUrl($recruiting));
        $this->assertSame('weak_company_apply_url', ApplyUrlPreference::companyApplyUrlIssue('azubiyo', $tarif));
        $this->assertSame('weak_company_apply_url', ApplyUrlPreference::companyApplyUrlIssue('azubiyo', $video));
        $this->assertNull(ApplyUrlPreference::companyApplyUrlIssue('azubiyo', $recruiting));
        $this->assertNull(ApplyUrlPreference::sanitizeStoredApplyUrl('azubiyo', $tarif));
        $this->assertSame($recruiting, ApplyUrlPreference::sanitizeStoredApplyUrl('azubiyo', $recruiting));
    }

    public function test_static_download_apply_url_rejects_brochure_pdf(): void
    {
        $albbwPdf = 'https://www.albbw.de/fileadmin/user_upload/downloads/Flyer-und-Infomaterialien/Fachbroschuere_Berufliche_Ausbildung-web.pdf';

        $this->assertTrue(ApplyUrlPreference::isStaticDownloadApplyUrl($albbwPdf));
        $this->assertSame(
            'static_download_apply_url',
            ApplyUrlPreference::companyApplyUrlIssue('arbeitsagentur.de', $albbwPdf),
        );
        $this->assertFalse(ApplyUrlPreference::isUsableCompanyApplyUrl('arbeitsagentur.de', $albbwPdf));
        $this->assertNull(ApplyUrlPreference::sanitizeStoredApplyUrl('arbeitsagentur.de', $albbwPdf));
        $this->assertNull(
            ApplyUrlPreference::companyApplyUrlIssue(
                'arbeitsagentur.de',
                'https://karriere.firma.test/jobs/1/apply',
            ),
        );
    }

    public function test_search_results_apply_url_rejects_niedersachsen_suchwort(): void
    {
        $niedersachsen = 'https://karriere.niedersachsen.de/Stellenangebote.html?typ=&berufsgruppen=&besoldungsentgeltgruppen=&suchwort=83075';

        $this->assertTrue(ApplyUrlPreference::isSearchResultsApplyUrl($niedersachsen));
        $this->assertSame(
            'search_results_apply_url',
            ApplyUrlPreference::companyApplyUrlIssue('ausbildung.de', $niedersachsen),
        );
        $this->assertFalse(ApplyUrlPreference::isUsableCompanyApplyUrl('ausbildung.de', $niedersachsen));
    }

    #[DataProvider('realBoardUrlProvider')]
    public function test_company_apply_url_issue_covers_real_board_shapes(
        string $source,
        ?string $url,
        ?string $expected,
    ): void {
        $this->assertSame($expected, ApplyUrlPreference::companyApplyUrlIssue($source, $url));
    }

    /**
     * @return array<string, array{0: string, 1: ?string, 2: ?string}>
     */
    public static function realBoardUrlProvider(): array
    {
        return [
            'missing empty' => ['azubiyo', null, 'missing_company_apply_url'],
            'missing blank' => ['azubiyo', '   ', 'missing_company_apply_url'],
            'azubiyo bewerben' => [
                'azubiyo',
                'https://www.azubiyo.de/stellenanzeigen/lidl/bewerben/',
                'board_only_apply_url',
            ],
            'arbeitsagentur ausbildungssuche' => [
                'arbeitsagentur.de',
                'https://www.arbeitsagentur.de/ausbildungssuche/ausbildungsangebot/17885',
                'board_only_apply_url',
            ],
            'arbeitsagentur jobsuche' => [
                'arbeitsagentur.de',
                'https://www.arbeitsagentur.de/jobsuche/jobdetail/10001-1004008455-S',
                'board_only_apply_url',
            ],
            'ausbildung stellen' => [
                'ausbildung.de',
                'https://www.ausbildung.de/stellen/ausbildung-mfa-f74973f2-b9ad-46be-896e-d316ea313d77/',
                'board_only_apply_url',
            ],
            'sbh homepage' => [
                'arbeitsagentur.de',
                'https://www.sbh-nordost.de/',
                'homepage_only_apply_url',
            ],
            'sbh locale root' => [
                'arbeitsagentur.de',
                'https://www.sbh-nordost.de/de',
                'weak_company_apply_url',
            ],
            'homepage plus utm' => [
                'azubiyo',
                'https://www.employer.example.test/?utm_source=azubiyo',
                'homepage_only_apply_url',
            ],
            'ist dualer bachelor' => [
                'azubiyo',
                'https://www.ist-hochschule.de/dualer-bachelor-online-marketing-und-marketingmanagement?wid=16&wdid=459',
                'weak_company_apply_url',
            ],
            'albbw pdf' => [
                'arbeitsagentur.de',
                'https://www.albbw.de/fileadmin/user_upload/downloads/Flyer-und-Infomaterialien/Fachbroschuere_Berufliche_Ausbildung-web.pdf',
                'static_download_apply_url',
            ],
            'niedersachsen search' => [
                'ausbildung.de',
                'https://karriere.niedersachsen.de/Stellenangebote.html?typ=&berufsgruppen=&besoldungsentgeltgruppen=&suchwort=83075',
                'search_results_apply_url',
            ],
            'mailto' => ['ausbildung.de', 'mailto:bewerbung@firma.example.test', 'weak_company_apply_url'],
            'javascript' => ['azubiyo', 'javascript:void(0)', 'weak_company_apply_url'],
            'ftp' => ['arbeitsagentur.de', 'ftp://files.firma.example.test/brochure.pdf', 'weak_company_apply_url'],
            'scheme-less' => ['azubiyo', 'www.firma.example.test/karriere', 'weak_company_apply_url'],
            'aplitrak' => [
                'azubiyo',
                'https://www.aplitrak.com/apply?adid=123',
                'weak_company_apply_url',
            ],
            'redirect wrapper' => [
                'ausbildung.de',
                'https://click.example.test/redirect?url=https://karriere.firma.example.test/jobs/apply',
                'weak_company_apply_url',
            ],
            'deichmann utm stays usable' => [
                'azubiyo',
                'https://www.deichmann-karriere.example.test/jobs/2025-30166/application-form/?utm_source=azubiyo',
                null,
            ],
            'avature job id stays usable' => [
                'ausbildung.de',
                'https://dpdhlgroup.avature.net/de_DE/jobs/ApplicationMethods?jobId=1',
                null,
            ],
            'recruitmentplatform job id stays usable' => [
                'ausbildung.de',
                'https://emea3.recruitmentplatform.com/apply-app/pages/application-form?jobId=Q91FK026203F3',
                null,
            ],
        ];
    }

    public function test_unwrap_embedded_http_url_keeps_company_target_and_drops_tracker(): void
    {
        $wrapper = 'https://click.example.test/redirect?url=https://karriere.firma.example.test/jobs/apply';

        $this->assertSame(
            'https://karriere.firma.example.test/jobs/apply',
            ApplyUrlPreference::unwrapEmbeddedHttpUrl($wrapper),
        );
        $this->assertSame(
            'https://karriere.firma.example.test/jobs/apply',
            ApplyUrlPreference::sanitizeStoredApplyUrl('ausbildung.de', $wrapper),
        );
        $this->assertNull(ApplyUrlPreference::sanitizeStoredApplyUrl(
            'azubiyo',
            'https://www.aplitrak.com/apply?adid=123',
        ));
        $deichmann = 'https://www.deichmann-karriere.example.test/jobs/2025-30166/application-form/?utm_source=azubiyo';
        $this->assertSame(
            $deichmann,
            ApplyUrlPreference::preferStrongCompanyApplyUrl(
                'ausbildung.de',
                'https://www.ausbildung.de/stellen/example/bewerben',
                'https://www.employer.example.test/',
                'https://click.example.test/out?url='.rawurlencode($deichmann),
            ),
        );
    }

    public function test_search_results_does_not_flag_concrete_job_urls(): void
    {
        $this->assertFalse(ApplyUrlPreference::isSearchResultsApplyUrl(
            'https://emea3.recruitmentplatform.com/apply-app/pages/application-form?jobId=Q91FK026203F3',
        ));
        $this->assertNull(ApplyUrlPreference::companyApplyUrlIssue(
            'ausbildung.de',
            'https://emea3.recruitmentplatform.com/apply-app/pages/application-form?jobId=Q91FK026203F3',
        ));
        $this->assertFalse(ApplyUrlPreference::isSearchResultsApplyUrl(
            'https://jobs.employer.example.test/Stellenangebote.html?jobId=42',
        ));
    }
}
