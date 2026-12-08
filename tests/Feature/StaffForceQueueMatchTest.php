<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\ListingKind;
use App\Enums\MatchHardSkipReason;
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

class StaffForceQueueMatchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([PrepareApplicationDocsJob::class]);
    }

    public function test_staff_force_queues_skipped_match_and_creates_queued_application(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create(['name' => 'Force Queue Candidate']);
        $listing = Listing::factory()->forSource('ausbildung.de')->create([
            'title' => 'IT Ausbildung Berlin',
            'city' => 'Berlin',
            'country' => 'DE',
            'category' => 'IT',
        ]);

        $match = CandidateListingMatch::factory()
            ->for($candidate)
            ->for($listing)
            ->hardSkip(MatchHardSkipReason::Industry)
            ->withSoftSignals([
                'position' => [
                    'mismatch' => true,
                    'quality' => 'none',
                    'reason' => 'title_no_overlap',
                ],
            ])
            ->create();

        $response = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue')
            ->assertOk()
            ->assertJsonPath('match.status', 'queued')
            ->assertJsonPath('match.hardSkipReason', null)
            ->assertJsonPath('match.forceQueuedBy', $staff->id)
            ->assertJsonPath('match.softSignals.position.reason', 'title_no_overlap')
            ->assertJsonPath('match.listingSource', 'ausbildung.de')
            ->assertJsonPath('application.status', 'queued')
            ->assertJsonPath('application.site', 'ausbildung.de')
            ->assertJsonPath('application.userId', $candidate->id)
            ->assertJsonPath('application.listingId', $listing->id);

        $match->refresh();
        $this->assertSame(MatchStatus::Queued, $match->status);
        $this->assertNull($match->hard_skip_reason);
        $this->assertSame($staff->id, $match->force_queued_by);
        $this->assertNotNull($match->force_queued_at);
        $this->assertNotNull($match->queued_at);
        $this->assertSame(
            'title_no_overlap',
            $match->soft_signals['position']['reason'] ?? null,
        );

        $this->assertSame(1, Application::query()->count());
        $application = Application::query()->first();
        $this->assertNotNull($application);
        $this->assertSame(ApplicationStatus::Queued, $application->status);
        $this->assertSame($match->id, $application->candidate_listing_match_id);
        $this->assertNotSame(ApplicationStatus::Submitted, $application->status);
        $this->assertSame($application->id, $response->json('application.id'));
    }

    public function test_force_queue_bypasses_path_type_skip(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        Profile::factory()->for($candidate)->create([
            'desired_path' => 'ausbildung',
            'desired_path_types' => ['ausbildung'],
        ]);
        $listing = Listing::factory()->forSource('azubiyo')->create([
            'kind' => ListingKind::Ausbildung,
            'title' => 'Duales Studium Informatik (B.Sc.)',
            'apply_url' => 'https://karriere.employer.test/jobs/dual/apply',
        ]);

        $match = CandidateListingMatch::factory()
            ->for($candidate)
            ->for($listing)
            ->hardSkip(MatchHardSkipReason::PathType)
            ->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue')
            ->assertOk()
            ->assertJsonPath('match.status', 'queued')
            ->assertJsonPath('match.hardSkipReason', null)
            ->assertJsonPath('application.status', 'queued');

        $this->assertSame(MatchStatus::Queued, $match->fresh()->status);
        $this->assertSame(1, Application::query()->count());
    }

    public function test_repeat_force_queue_on_queued_match_returns_409(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $listing = Listing::factory()->create();

        $match = CandidateListingMatch::factory()
            ->for($candidate)
            ->for($listing)
            ->hardSkip(MatchHardSkipReason::NotGermany)
            ->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue')
            ->assertOk();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue')
            ->assertStatus(409)
            ->assertJsonPath('code', 'match_not_skipped');

        $this->assertSame(1, Application::query()->count());
        $application = Application::query()->first();
        $this->assertNotNull($application);
        $this->assertSame(ApplicationStatus::Queued, $application->status);
        $this->assertNotSame(ApplicationStatus::Submitted, $application->status);
    }

    public function test_auto_queued_match_cannot_be_force_queued(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $listing = Listing::factory()->create();

        $match = CandidateListingMatch::factory()
            ->for($candidate)
            ->for($listing)
            ->queued()
            ->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue')
            ->assertStatus(409)
            ->assertJsonPath('code', 'match_not_skipped');

        $this->assertSame(0, Application::query()->count());
    }

    public function test_user_role_cannot_force_queue(): void
    {
        $user = User::factory()->create();
        $candidate = User::factory()->create();
        $match = CandidateListingMatch::factory()
            ->for($candidate)
            ->hardSkip()
            ->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue')
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_guest_cannot_force_queue(): void
    {
        $match = CandidateListingMatch::factory()->hardSkip()->create();

        $this->postJson('/api/v1/matches/'.$match->id.'/force-queue')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'invalid_credentials');
    }

    public function test_unknown_match_returns_404(): void
    {
        $staff = User::factory()->staff()->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/999999/force-queue')
            ->assertNotFound();
    }

    public function test_admin_can_force_queue_skipped_match(): void
    {
        $admin = User::factory()->admin()->create();
        $candidate = User::factory()->create();
        $match = CandidateListingMatch::factory()
            ->for($candidate)
            ->hardSkip(MatchHardSkipReason::Education)
            ->create();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue')
            ->assertOk()
            ->assertJsonPath('match.forceQueuedBy', $admin->id)
            ->assertJsonPath('application.status', 'queued');
    }

    public function test_force_queue_rejects_board_only_apply_url_with_specific_message(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $listing = Listing::factory()->forSource('arbeitsagentur.de')->create([
            'url' => 'https://www.arbeitsagentur.de/ausbildungssuche/ausbildungsangebot/1',
            'apply_url' => null,
        ]);

        $match = CandidateListingMatch::factory()
            ->for($candidate)
            ->for($listing)
            ->hardSkip()
            ->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue')
            ->assertStatus(422)
            ->assertJsonPath('code', 'missing_company_apply_url')
            ->assertJsonPath('message', 'Only matches with an off-board company apply URL can be queued.');
    }

    public function test_force_queue_rejects_homepage_only_apply_url_with_specific_message(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $listing = Listing::factory()->forSource('arbeitsagentur.de')->create([
            'url' => 'https://www.arbeitsagentur.de/ausbildungssuche/ausbildungsangebot/2',
            'apply_url' => 'https://www.sbh-nordost.de/',
        ]);

        $match = CandidateListingMatch::factory()
            ->for($candidate)
            ->for($listing)
            ->hardSkip()
            ->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue')
            ->assertStatus(422)
            ->assertJsonPath('code', 'missing_company_apply_url')
            ->assertJsonPath('message', 'Only matches with a direct company apply page can be queued - homepage-only links are not enough.');
    }
}
