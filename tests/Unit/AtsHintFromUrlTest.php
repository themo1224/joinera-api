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
            ['https://careers.example.com/apply', AtsHintFromUrl::BUCKET_OTHER],
            ['', AtsHintFromUrl::BUCKET_OTHER],
        ];
    }

    public function test_normalize_hint_and_softgarden_curated(): void
    {
        $hint = new AtsHintFromUrl;

        $this->assertSame(AtsHintFromUrl::BUCKET_SOFTGARDEN, $hint->normalizeHint('Softgarden'));
        $this->assertSame(AtsHintFromUrl::BUCKET_OTHER, $hint->normalizeHint('unknown'));
        $this->assertSame(AtsHintFromUrl::BUCKET_OTHER, $hint->normalizeHint('workday'));
        $this->assertTrue($hint->isSoftgardenCurated(AtsHintFromUrl::BUCKET_SOFTGARDEN));
        $this->assertTrue($hint->isSoftgardenCurated(AtsHintFromUrl::BUCKET_SWISSLIFE));
        $this->assertFalse($hint->isSoftgardenCurated(AtsHintFromUrl::BUCKET_PERSONIO));
    }
}
