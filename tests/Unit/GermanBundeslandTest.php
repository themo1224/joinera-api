<?php

namespace Tests\Unit;

use App\Support\GermanBundesland;
use App\Support\ListingLocation;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GermanBundeslandTest extends TestCase
{
    #[DataProvider('plzProvider')]
    public function test_code_from_plz(string $plz, ?string $expected): void
    {
        $this->assertSame($expected, GermanBundesland::codeFromPlz($plz));
    }

    /**
     * @return list<array{0: string, 1: ?string}>
     */
    public static function plzProvider(): array
    {
        return [
            ['10115', 'BE'],
            ['80331', 'BY'],
            ['20095', 'HH'],
            ['50667', 'NW'],
            ['01067', 'SN'],
            ['99999', null],
            ['123', null],
            ['', null],
        ];
    }

    public function test_listing_location_extracts_plz_and_province(): void
    {
        $location = new ListingLocation;

        $this->assertSame('10115', $location->extractPlz('10115 Berlin'));
        $this->assertSame('BE', $location->provinceCode('10115 Berlin'));
        $this->assertSame('BY', $location->provinceCode('80331 München'));
        $this->assertNull($location->extractPlz('Berlin'));
        $this->assertNull($location->provinceCode('Berlin'));
        $this->assertNull($location->provinceCode(null));
    }

    public function test_province_allowed_semantics(): void
    {
        $location = new ListingLocation;

        $this->assertTrue($location->provinceAllowed([], '80331 München'));
        $this->assertTrue($location->provinceAllowed(['BE'], 'Berlin'));
        $this->assertTrue($location->provinceAllowed(['BE'], '10115 Berlin'));
        $this->assertFalse($location->provinceAllowed(['BE'], '80331 München'));
        $this->assertTrue($location->provinceAllowed(['BE', 'BY'], '80331 München'));
    }

    public function test_normalize_list_uppercases_and_dedupes(): void
    {
        $this->assertSame(['BE', 'BY'], GermanBundesland::normalizeList(['be', 'BY', 'be', 'XX']));
        $this->assertSame([], GermanBundesland::normalizeList(null));
    }
}
