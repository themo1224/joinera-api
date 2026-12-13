<?php

namespace Tests\Unit;

use App\Models\Listing;
use App\Services\ClassifyListingApplyLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassifyListingApplyLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_ready_when_company_apply_url_is_usable(): void
    {
        $listing = Listing::factory()->forSource('azubiyo')->create([
            'apply_url' => 'https://karriere.firma.example.test/jobs/1/bewerben',
            'url' => 'https://www.azubiyo.de/stellen/1',
        ]);

        $status = app(ClassifyListingApplyLink::class)->status($listing);

        $this->assertSame(ClassifyListingApplyLink::READY, $status);
    }

    public function test_needs_better_link_for_board_only_url(): void
    {
        $listing = Listing::factory()->forSource('azubiyo')->create([
            'apply_url' => 'https://www.azubiyo.de/stellen/1/bewerben',
            'url' => 'https://www.azubiyo.de/stellen/1',
        ]);

        $status = app(ClassifyListingApplyLink::class)->status($listing);

        $this->assertSame(ClassifyListingApplyLink::NEEDS_BETTER_LINK, $status);
    }
}
