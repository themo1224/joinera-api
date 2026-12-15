<?php

namespace Tests\Unit;

use App\Support\AtsHintFromUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AtsHintFromUrlTest extends TestCase
{
    #[DataProvider('urlBucketProvider')]
    public function test_infer_maps_hosts_to_buckets(string $url, string $expected): void
    {
        $this->assertSame($expected, (new AtsHintFromUrl)->infer($url));
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function urlBucketProvider(): array
    {
        return [
            ['https://obeta.softgarden.io/job/1/Bewerbung', AtsHintFromUrl::BUCKET_SOFTGARDEN],
            ['https://jobdb.softgarden.de/jobdb/public/jobposting/applyonline/click?jp=1', AtsHintFromUrl::BUCKET_SOFTGARDEN],
            ['https://acme.jobs.personio.de/job/123', AtsHintFromUrl::BUCKET_PERSONIO],
            ['https://acme.recruitee.com/o/engineer', AtsHintFromUrl::BUCKET_RECRUITEE],
            ['https://onlyfy.io/apply/xyz', AtsHintFromUrl::BUCKET_ONLYFY],
            ['https://www.xing.com/jobs/onlyfy-demo', AtsHintFromUrl::BUCKET_ONLYFY],
            ['https://karriere.swisslife-select.de/apply/1', AtsHintFromUrl::BUCKET_SWISSLIFE],
            ['https://karriere.swisslife.de/jobs/1', AtsHintFromUrl::BUCKET_SWISSLIFE],
            ['https://career5.successfactors.eu/career?company=tchibogmbhP&career_job_req_id=59226', AtsHintFromUrl::BUCKET_SUCCESSFACTORS],
            ['https://acme.successfactors.com/sfcareer/jobreqcareer?jobId=1', AtsHintFromUrl::BUCKET_SUCCESSFACTORS],
            ['https://career55.sapsf.eu/careers?company=helmag', AtsHintFromUrl::BUCKET_SUCCESSFACTORS],
            ['https://jobs.helmag.com/talentcommunity/apply/1364636055/?locale=de_DE', AtsHintFromUrl::BUCKET_SUCCESSFACTORS],
            ['https://ukm-production.p78quickapply.com/comp78sfrecruitingp78quickapplyui/index.html?Reqid=12372#/Attachment', AtsHintFromUrl::BUCKET_SUCCESSFACTORS],
            ['https://example.com/app#/PersonalInfo', AtsHintFromUrl::BUCKET_SUCCESSFACTORS],
            ['https://recruitingapp-5141.de.umantis.com/Vacancies/1791/Application/New/1', AtsHintFromUrl::BUCKET_UMANTIS],
            ['https://karriere.drwolffgroup.com/Vacancies/1418/Application/New/1', AtsHintFromUrl::BUCKET_UMANTIS],
            ['https://lindtspruengli.wd103.myworkdayjobs.com/de-DE/LindtSpruengliGroupCareers/job/Ausbildung-zum-Koch--m-w-d-_JR103514/apply/autofillWithResume', AtsHintFromUrl::BUCKET_WORKDAY],
            ['https://careers.example.com/apply', AtsHintFromUrl::BUCKET_OTHER],
            ['', AtsHintFromUrl::BUCKET_OTHER],
        ];
    }

    public function test_normalize_hint_and_softgarden_curated(): void
    {
        $hint = new AtsHintFromUrl;

        $this->assertSame(AtsHintFromUrl::BUCKET_SOFTGARDEN, $hint->normalizeHint('Softgarden'));
        $this->assertSame(AtsHintFromUrl::BUCKET_OTHER, $hint->normalizeHint('unknown'));
        $this->assertSame(AtsHintFromUrl::BUCKET_WORKDAY, $hint->normalizeHint('workday'));
        $this->assertTrue($hint->isSoftgardenCurated(AtsHintFromUrl::BUCKET_SOFTGARDEN));
        $this->assertTrue($hint->isSoftgardenCurated(AtsHintFromUrl::BUCKET_SWISSLIFE));
        $this->assertFalse($hint->isSoftgardenCurated(AtsHintFromUrl::BUCKET_PERSONIO));
    }
}
