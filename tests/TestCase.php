<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Keep keyword intake loops small in tests; production uses full taxonomy terms.
        // Wide lookback so fixture posted_at values (incl. 2021 BA samples) stay eligible;
        // dedicated lookback tests override this.
        config([
            'joinera.sites.intake_search_terms' => ['mfa', 'pflegefachkraft', 'koch'],
            'joinera.sites.intake_lookback_days' => 10000,
        ]);
    }
}
