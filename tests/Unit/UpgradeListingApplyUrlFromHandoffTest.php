<?php

namespace Tests\Unit;

use App\Models\Application;
use App\Models\Listing;
use App\Models\User;
use App\Services\Apply\UpgradeListingApplyUrlFromHandoff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpgradeListingApplyUrlFromHandoffTest extends TestCase
{
    use RefreshDatabase;

    public function test_upgrades_weak_marketing_url_to_successfactors_handoff(): void
    {
        $listing = Listing::factory()->forSource('ausbildung.de')->create([
            'apply_url' => 'https://www.tchibo.de/',
            'url' => 'https://www.ausbildung.de/stellen/1',
        ]);
        $user = User::factory()->create();
        $application = Application::factory()->create([
            'user_id' => $user->id,
            'listing_id' => $listing->id,
            'site' => 'company',
        ]);

        $handoff = 'https://career5.successfactors.eu/career?company=tchibogmbhP&career_job_req_id=59226&lang=de_DE';
        $result = (new UpgradeListingApplyUrlFromHandoff)->handle($application, [
            'apply_handoff_url' => $handoff,
        ]);

        $this->assertTrue($result['upgraded'], json_encode($result));
        $listing->refresh();
        $this->assertSame($handoff, $listing->apply_url);
        $this->assertNotNull($listing->apply_url_fixed_at);
    }

    public function test_rejects_board_easy_apply_handoff(): void
    {
        $listing = Listing::factory()->forSource('azubiyo')->create([
            'apply_url' => 'https://karriere.firma.example/ausbildung',
        ]);
        $user = User::factory()->create();
        $application = Application::factory()->create([
            'user_id' => $user->id,
            'listing_id' => $listing->id,
            'site' => 'company',
        ]);

        $before = $listing->apply_url;
        $result = (new UpgradeListingApplyUrlFromHandoff)->handle($application, [
            'apply_handoff_url' => 'https://www.azubiyo.de/stellen/easy-apply/123',
        ]);

        $this->assertFalse($result['upgraded']);
        $listing->refresh();
        $this->assertSame($before, $listing->apply_url);
    }

    public function test_rejects_successfactors_careers_home_handoff(): void
    {
        $job = 'https://jobs.helmag.com/job/Hamburg-Ausbildung-Koch-%28mwd%29-20097/1364636055/';
        $listing = Listing::factory()->forSource('ausbildung.de')->create([
            'apply_url' => $job,
        ]);
        $user = User::factory()->create();
        $application = Application::factory()->create([
            'user_id' => $user->id,
            'listing_id' => $listing->id,
            'site' => 'company',
        ]);

        $result = (new UpgradeListingApplyUrlFromHandoff)->handle($application, [
            'apply_handoff_url' => 'https://career55.sapsf.eu/careers?company=helmag',
        ]);

        $this->assertFalse($result['upgraded']);
        $this->assertSame('weak_company_apply_url', $result['code']);
        $listing->refresh();
        $this->assertSame($job, $listing->apply_url);
    }

    public function test_noop_without_handoff(): void
    {
        $listing = Listing::factory()->forSource('ausbildung.de')->create([
            'apply_url' => 'https://karriere.firma.example/apply',
        ]);
        $user = User::factory()->create();
        $application = Application::factory()->create([
            'user_id' => $user->id,
            'listing_id' => $listing->id,
        ]);

        $result = (new UpgradeListingApplyUrlFromHandoff)->handle($application, ['ready' => true]);
        $this->assertFalse($result['upgraded']);
        $this->assertSame('no_handoff', $result['code']);
    }
}
