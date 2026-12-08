<?php

namespace Tests\Unit;

use App\Support\CvDateDisplay;
use PHPUnit\Framework\TestCase;

class CvDateDisplayTest extends TestCase
{
    public function test_formats_iso_dates_for_german_cv(): void
    {
        $this->assertSame('01.2017', CvDateDisplay::format('2017-01-01'));
        $this->assertSame('03.2020', CvDateDisplay::format('2020-03'));
        $this->assertSame('2019', CvDateDisplay::format('2019'));
        $this->assertSame('heute', CvDateDisplay::format('heute'));
        $this->assertSame('heute', CvDateDisplay::format('present'));
    }

    public function test_range_joins_formatted_parts(): void
    {
        $this->assertSame('01.2017 – heute', CvDateDisplay::range('2017-01-01', 'heute'));
        $this->assertSame('2013–2017', CvDateDisplay::range('2013', '2017', '–'));
    }
}
