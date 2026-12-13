<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\ListingKind;
use App\Enums\MatchStatus;
use App\Jobs\PrepareApplicationDocsJob;
use App\Models\Application;
use App\Models\CandidateListingMatch;
use App\Models\Listing;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class StaffQueueSelectedMatchesTest extends TestCase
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

    public function test_staff_lists_proposed_matches_with_apply_cap_for_user(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create(['name' => 'Pick Candidate']);
        $listing = Listing::factory()->forSource('azubiyo')->create([
            'title' => 'Ausbildung MFA Proposed',
            'category' => 'mfa',
            'city' => 'Berlin',
            'apply_url' => 'https://karriere.employer.test/jobs/mfa/apply',
        ]);

        CandidateListingMatch::factory()
            ->for($candidate)
            ->for($listing)
            ->proposed()
            ->state(['rank_score' => 80])
            ->withSoftSignals([
                'position' => [
                    'mismatch' => true,
                    'quality' => 'none',
                    'reason' => 'title_no_overlap',
                ],
            ])
            ->create();

        CandidateListingMatch::factory()->for($candidate)->queued()->create();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/matches?status=proposed&userId='.$candidate->id)
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('matches.0.status', 'proposed')
            ->assertJsonPath('matches.0.listingTitle', 'Ausbildung MFA Proposed')
            ->assertJsonPath('matches.0.softSignals.position.reason', 'title_no_overlap')
            ->assertJsonPath('applyCap.cap', 10)
            ->assertJsonPath('applyCap.remaining', 10)
            ->assertJsonPath('applyCap.used', 0);
    }

    public function test_staff_queues_selected_proposed_matches(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $listingA = Listing::factory()->forSource('azubiyo')->create([
            'title' => 'Ausbildung MFA A',
            'category' => 'mfa',
        ]);
        $listingB = Listing::factory()->forSource('stepstone')->create([
            'title' => 'Ausbildung MFA B',
            'category' => 'mfa',
        ]);

        $matchA = CandidateListingMatch::factory()->for($candidate)->for($listingA)->proposed()->create();
        $matchB = CandidateListingMatch::factory()->for($candidate)->for($listingB)->proposed()->create();
        CandidateListingMatch::factory()->for($candidate)->proposed()->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/queue-selected', [
                'userId' => $candidate->id,
                'matchIds' => [$matchA->id, $matchB->id],
            ])
            ->assertOk()
            ->assertJsonPath('applications.0.status', 'queued')
            ->assertJsonPath('applications.1.status', 'queued')
            ->assertJsonPath('applyCap.used', 2)
            ->assertJsonPath('applyCap.remaining', 8);

        $this->assertSame(MatchStatus::Queued, $matchA->fresh()->status);
        $this->assertSame(MatchStatus::Queued, $matchB->fresh()->status);
        $this->assertSame(2, Application::query()->count());
        $this->assertSame(
            1,
            CandidateListingMatch::query()->where('status', MatchStatus::Proposed)->count(),
        );

        Queue::assertPushed(PrepareApplicationDocsJob::class, 2);
    }

    public function test_queue_selected_enforces_apply_cap(): void
    {
        config(['joinera.apply.cap' => 1]);

        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $matchA = CandidateListingMatch::factory()->for($candidate)->proposed()->create();
        $matchB = CandidateListingMatch::factory()->for($candidate)->proposed()->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/queue-selected', [
                'userId' => $candidate->id,
                'matchIds' => [$matchA->id, $matchB->id],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'apply_cap_reached')
            ->assertJsonPath('applyCap.remaining', 1);

        $this->assertSame(0, Application::query()->count());
        $this->assertSame(MatchStatus::Proposed, $matchA->fresh()->status);
    }

    public function test_queue_selected_rejects_non_proposed(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $match = CandidateListingMatch::factory()->for($candidate)->hardSkip()->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/queue-selected', [
                'userId' => $candidate->id,
                'matchIds' => [$match->id],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'match_not_proposed');
    }

    public function test_queue_selected_rejects_disallowed_path_type(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        Profile::factory()->for($candidate)->create([
            'desired_path' => 'ausbildung',
            'desired_path_types' => ['ausbildung'],
        ]);

        $listing = Listing::factory()->forSource('azubiyo')->create([
            'kind' => ListingKind::Ausbildung,
            'title' => 'Duales Studium MFA (B.A.)',
            'category' => 'mfa',
            'apply_url' => 'https://karriere.employer.test/jobs/dual/apply',
        ]);
        $match = CandidateListingMatch::factory()->for($candidate)->for($listing)->proposed()->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/queue-selected', [
                'userId' => $candidate->id,
                'matchIds' => [$match->id],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'path_type_not_allowed');

        $this->assertSame(MatchStatus::Proposed, $match->fresh()->status);
        $this->assertSame(0, Application::query()->count());
    }

    public function test_queue_selected_rejects_off_path_listing(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $listing = Listing::factory()->forSource('azubiyo')->create([
            'title' => 'Ausbildung zum Straßenbauer (m/w/d)',
            'category' => null,
            'apply_url' => 'https://karriere.employer.test/jobs/strasse/apply',
        ]);
        $match = CandidateListingMatch::factory()->for($candidate)->for($listing)->proposed()->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/queue-selected', [
                'userId' => $candidate->id,
                'matchIds' => [$match->id],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'listing_off_path');

        $this->assertSame(MatchStatus::Proposed, $match->fresh()->status);
        $this->assertSame(0, Application::query()->count());
    }

    public function test_queue_selected_rejects_disallowed_province(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        Profile::factory()->for($candidate)->create([
            'province' => ['BE'],
        ]);

        $listing = Listing::factory()->forSource('azubiyo')->create([
            'kind' => ListingKind::Ausbildung,
            'title' => 'Ausbildung MFA (m/w/d)',
            'category' => 'mfa',
            'city' => '80331 München',
            'apply_url' => 'https://karriere.employer.test/jobs/mfa-by/apply',
        ]);
        $match = CandidateListingMatch::factory()->for($candidate)->for($listing)->proposed()->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/queue-selected', [
                'userId' => $candidate->id,
                'matchIds' => [$match->id],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'province_not_allowed');

        $this->assertSame(MatchStatus::Proposed, $match->fresh()->status);
        $this->assertSame(0, Application::query()->count());
    }

    public function test_queue_selected_rejects_board_only_apply_url(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $listing = Listing::factory()->forSource('arbeitsagentur.de')->create([
            'url' => 'https://www.arbeitsagentur.de/ausbildungssuche/ausbildungsangebot/1',
            'apply_url' => 'https://www.arbeitsagentur.de/ausbildungssuche/ausbildungsangebot/1',
        ]);
        $match = CandidateListingMatch::factory()->for($candidate)->for($listing)->proposed()->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/queue-selected', [
                'userId' => $candidate->id,
                'matchIds' => [$match->id],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'board_only_apply_url')
            ->assertJsonPath('message', 'Only matches with an off-board company apply URL can be queued.');

        $this->assertSame(MatchStatus::Proposed, $match->fresh()->status);
        $this->assertSame(0, Application::query()->count());
    }

    public function test_queue_selected_rejects_bare_company_homepage(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $listing = Listing::factory()->forSource('arbeitsagentur.de')->create([
            'url' => 'https://www.arbeitsagentur.de/ausbildungssuche/ausbildungsangebot/2',
            'apply_url' => 'https://www.sbh-nordost.de/',
        ]);
        $match = CandidateListingMatch::factory()->for($candidate)->for($listing)->proposed()->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/queue-selected', [
                'userId' => $candidate->id,
                'matchIds' => [$match->id],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'homepage_only_apply_url')
            ->assertJsonPath('message', 'Only matches with a direct company apply page can be queued - homepage-only links are not enough.');

        $this->assertSame(MatchStatus::Proposed, $match->fresh()->status);
    }

    public function test_queue_selected_rejects_other_users_matches(): void
    {
        $staff = User::factory()->staff()->create();
        $one = User::factory()->create();
        $two = User::factory()->create();
        $match = CandidateListingMatch::factory()->for($two)->proposed()->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/queue-selected', [
                'userId' => $one->id,
                'matchIds' => [$match->id],
            ])
            ->assertNotFound()
            ->assertJsonPath('code', 'not_found');
    }

    public function test_queued_application_counts_toward_cap(): void
    {
        config(['joinera.apply.cap' => 1]);

        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $listing = Listing::factory()->create();
        $queuedMatch = CandidateListingMatch::factory()->for($candidate)->for($listing)->queued()->create();
        Application::factory()->forMatch($queuedMatch)->create([
            'status' => ApplicationStatus::Queued,
        ]);

        $proposed = CandidateListingMatch::factory()->for($candidate)->proposed()->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/queue-selected', [
                'userId' => $candidate->id,
                'matchIds' => [$proposed->id],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'apply_cap_reached')
            ->assertJsonPath('applyCap.used', 1)
            ->assertJsonPath('applyCap.remaining', 0);
    }
}
