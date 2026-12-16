<?php

namespace Tests\Unit;

use App\Models\Listing;
use App\Services\ClassifyListingApplyLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassifyListingApplyLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Rule-path coverage; AI gate has its own feature tests.
        config(['joinera.mode_b.ai_apply_url.enabled' => false]);
    }

    public function test_ready_when_company_apply_url_is_usable(): void
    {
        $listing = Listing::factory()->forSource('azubiyo')->create([
            'apply_url' => 'https://karriere.firma.example.test/jobs/1/bewerben',
            'url' => 'https://www.azubiyo.de/stellen/1',
        ]);

        $classifier = app(ClassifyListingApplyLink::class);

        $this->assertSame(ClassifyListingApplyLink::READY, $classifier->status($listing));
        $this->assertSame(ClassifyListingApplyLink::READY, $classifier->rulesOnlyStatus($listing));
        $this->assertTrue($classifier->isReadyRulesOnly($listing));
    }

    public function test_needs_better_link_for_board_only_url(): void
    {
        $listing = Listing::factory()->forSource('azubiyo')->create([
            'apply_url' => 'https://www.azubiyo.de/stellen/1/bewerben',
            'url' => 'https://www.azubiyo.de/stellen/1',
        ]);

        $classifier = app(ClassifyListingApplyLink::class);

        $this->assertSame(ClassifyListingApplyLink::NEEDS_BETTER_LINK, $classifier->status($listing));
        $this->assertSame(ClassifyListingApplyLink::NEEDS_BETTER_LINK, $classifier->rulesOnlyStatus($listing));
        $this->assertFalse($classifier->isReadyRulesOnly($listing));
    }

    public function test_ai_demotes_homepage_when_rules_pass(): void
    {
        config(['joinera.mode_b.ai_apply_url.enabled' => true]);

        $fake = new \App\Services\Ai\FakeLlmClient;
        $fake->queueContent(json_encode([
            'class' => 'homepage',
            'confidence' => 0.92,
            'reason' => 'bare careers root',
            'refuse_reason' => null,
        ], JSON_THROW_ON_ERROR));
        $this->app->instance(\App\Contracts\LlmClient::class, $fake);

        $listing = Listing::factory()->forSource('azubiyo')->create([
            'apply_url' => 'https://karriere.firma.example.test/jobs/1/bewerben',
            'url' => 'https://www.azubiyo.de/stellen/1',
        ]);

        $status = app(ClassifyListingApplyLink::class)->status($listing);

        $this->assertSame(ClassifyListingApplyLink::NEEDS_BETTER_LINK, $status);
    }
}
