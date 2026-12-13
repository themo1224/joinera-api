<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Jobs\PrepareApplicationDocsJob;
use App\Models\Application;
use App\Models\CandidateListingMatch;
use App\Models\Listing;
use App\Models\User;
use App\Services\AssignListingsToApplicants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class StaffAssignListingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'joinera.apply.cap' => 10,
            'joinera.apply.cap_window' => 'daily',
        ]);

        Queue::fake([PrepareApplicationDocsJob::class]);
    }

    public function test_staff_assigns_listings_to_applicants_with_admin_override(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create(['name' => 'Assign Candidate']);
        $listingA = Listing::factory()->forSource('azubiyo')->create([
            'title' => 'Pflegefachkraft A',
            'category' => 'pflegefachkraft',
            'apply_url' => 'https://karriere.employer.test/jobs/a/apply',
        ]);
        $listingB = Listing::factory()->forSource('azubiyo')->create([
            'title' => 'Pflegefachkraft B',
            'category' => 'pflegefachkraft',
            'apply_url' => 'https://karriere.employer.test/jobs/b/apply',
        ]);

        CandidateListingMatch::factory()
            ->for($candidate)
            ->for($listingA)
            ->hardSkip(MatchHardSkipReason::Industry)
            ->create();

        $response = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/assign', [
                'listingIds' => [$listingA->id, $listingB->id],
                'userIds' => [$candidate->id],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('summary.ok', 2)
            ->assertJsonPath('summary.failed', 0);

        $this->assertSame(2, Application::query()->where('status', ApplicationStatus::Queued)->count());
        $this->assertSame(2, CandidateListingMatch::query()->where('status', MatchStatus::Queued)->count());

        $forced = CandidateListingMatch::query()->where('listing_id', $listingA->id)->first();
        $this->assertNotNull($forced);
        $this->assertSame($staff->id, $forced->force_queued_by);
        $this->assertSame(AssignListingsToApplicants::DEFAULT_REASON, $forced->force_queue_reason);
        $this->assertSame(MatchHardSkipReason::Industry, $forced->force_queued_from_hard_skip_reason);

        $codes = collect($response->json('results'))->pluck('code')->all();
        $this->assertContains('queued', $codes);
    }

    public function test_assign_reports_missing_apply_url_and_continues(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $ready = Listing::factory()->forSource('azubiyo')->create([
            'title' => 'Ready Pflege',
            'category' => 'pflegefachkraft',
            'apply_url' => 'https://karriere.employer.test/jobs/ready/apply',
            'url' => 'https://www.azubiyo.de/stellen/ready',
        ]);
        $weak = Listing::factory()->forSource('azubiyo')->create([
            'title' => 'Weak Pflege',
            'category' => 'pflegefachkraft',
            'apply_url' => 'https://www.azubiyo.de/stellen/board/bewerben',
            'url' => 'https://www.azubiyo.de/stellen/board',
        ]);

        $response = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/assign', [
                'listingIds' => [$ready->id, $weak->id],
                'userIds' => [$candidate->id],
            ])
            ->assertOk()
            ->assertJsonPath('summary.ok', 1)
            ->assertJsonPath('summary.failed', 1);

        $this->assertSame(1, Application::query()->count());

        $failed = collect($response->json('results'))->firstWhere('ok', false);
        $this->assertNotNull($failed);
        $this->assertSame($weak->id, $failed['listingId']);
        $this->assertNotNull($failed['code']);
    }

    public function test_assign_respects_apply_cap_per_candidate(): void
    {
        config(['joinera.apply.cap' => 1]);

        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $listingA = Listing::factory()->forSource('azubiyo')->create([
            'apply_url' => 'https://karriere.employer.test/jobs/a/apply',
            'category' => 'mfa',
        ]);
        $listingB = Listing::factory()->forSource('azubiyo')->create([
            'apply_url' => 'https://karriere.employer.test/jobs/b/apply',
            'category' => 'mfa',
        ]);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/assign', [
                'listingIds' => [$listingA->id, $listingB->id],
                'userIds' => [$candidate->id],
            ])
            ->assertOk()
            ->assertJsonPath('summary.ok', 1)
            ->assertJsonPath('summary.failed', 1);

        $this->assertSame(1, Application::query()->count());
        $codes = CandidateListingMatch::query()->pluck('status')->all();
        $this->assertContains(MatchStatus::Queued, $codes);
    }

    public function test_assign_is_noop_for_already_queued_pair(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $listing = Listing::factory()->forSource('azubiyo')->create([
            'apply_url' => 'https://karriere.employer.test/jobs/a/apply',
            'category' => 'mfa',
        ]);

        $match = CandidateListingMatch::factory()
            ->for($candidate)
            ->for($listing)
            ->queued()
            ->create();

        Application::factory()->create([
            'user_id' => $candidate->id,
            'listing_id' => $listing->id,
            'candidate_listing_match_id' => $match->id,
            'status' => ApplicationStatus::Queued,
            'site' => 'azubiyo',
        ]);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/assign', [
                'listingIds' => [$listing->id],
                'userIds' => [$candidate->id],
            ])
            ->assertOk()
            ->assertJsonPath('summary.ok', 1)
            ->assertJsonPath('summary.alreadyQueued', 1)
            ->assertJsonPath('results.0.code', 'already_queued');

        $this->assertSame(1, Application::query()->count());
    }

    public function test_guest_cannot_assign_listings(): void
    {
        $this->postJson('/api/v1/matches/assign', [
            'listingIds' => [1],
            'userIds' => [1],
        ])
            ->assertUnauthorized();
    }
}
