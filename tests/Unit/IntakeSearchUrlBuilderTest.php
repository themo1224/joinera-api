<?php

namespace Tests\Unit;

use App\Support\IntakeSearchUrlBuilder;
use PHPUnit\Framework\TestCase;

class IntakeSearchUrlBuilderTest extends TestCase
{
    public function test_azubiyo_and_ausbildung_urls_include_keyword_query(): void
    {
        $az = IntakeSearchUrlBuilder::azubiyoSearchUrl(
            'https://www.azubiyo.de/stellenmarkt/',
            'mfa',
            1,
        );
        $this->assertStringContainsString('q=mfa', $az);
        $this->assertStringContainsString('/stellenmarkt/', $az);

        $az2 = IntakeSearchUrlBuilder::azubiyoSearchUrl(
            'https://www.azubiyo.de/stellenmarkt/',
            'mfa',
            2,
        );
        $this->assertStringContainsString('/stellenmarkt/2/', $az2);
        $this->assertStringContainsString('q=mfa', $az2);

        $ad = IntakeSearchUrlBuilder::ausbildungDeSearchUrl(
            'https://www.ausbildung.de/suche/',
            'pflegefachkraft',
            2,
        );
        $this->assertStringContainsString('q=pflegefachkraft', $ad);
        $this->assertStringContainsString('page=2', $ad);
    }

    public function test_arbeitsagentur_urls_include_was_param(): void
    {
        $jobs = IntakeSearchUrlBuilder::arbeitsagenturJobsUrl(
            'https://rest.arbeitsagentur.de/jobboerse/jobsuche-service',
            'MFA',
            1,
        );
        $this->assertStringContainsString('was=MFA', $jobs);

        $ausb = IntakeSearchUrlBuilder::arbeitsagenturAusbildungUrl(
            'https://rest.arbeitsagentur.de/infosysbub/absuche',
            'Koch',
            2,
        );
        $this->assertStringContainsString('was=Koch', $ausb);
        $this->assertStringContainsString('page=1', $ausb);
    }
}
