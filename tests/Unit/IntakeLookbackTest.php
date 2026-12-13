<?php

namespace Tests\Unit;

use App\Support\IntakeLookback;
use Carbon\Carbon;
use Tests\TestCase;

class IntakeLookbackTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_null_posted_at_is_within_lookback(): void
    {
        Carbon::setTestNow('2026-12-09 12:00:00');
        config(['joinera.sites.intake_lookback_days' => 60]);

        $this->assertTrue(IntakeLookback::isWithinLookback(null));
        $this->assertTrue(IntakeLookback::isWithinLookback(''));
    }

    public function test_recent_date_within_lookback_old_date_outside(): void
    {
        Carbon::setTestNow('2026-12-09 12:00:00');
        config(['joinera.sites.intake_lookback_days' => 60]);

        $this->assertTrue(IntakeLookback::isWithinLookback('2026-11-01'));
        $this->assertFalse(IntakeLookback::isWithinLookback('2026-08-01'));
        $this->assertSame(60, IntakeLookback::days());
    }

    public function test_page_is_past_lookback_when_all_dated_items_are_old(): void
    {
        Carbon::setTestNow('2026-12-09 12:00:00');
        config(['joinera.sites.intake_lookback_days' => 60]);

        $this->assertFalse(IntakeLookback::pageIsPastLookback([null, null]));
        $this->assertFalse(IntakeLookback::pageIsPastLookback(['2026-11-01', '2026-08-01']));
        $this->assertTrue(IntakeLookback::pageIsPastLookback(['2026-08-01', '2026-07-15']));
    }
}
