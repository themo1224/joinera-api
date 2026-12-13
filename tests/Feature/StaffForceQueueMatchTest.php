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
use PHPUnit\Framework\Attributes\DataProvider;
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
            ->hardSkip(MatchHardSkipReason::NotGermany)
            ->withSoftSignals([
                'position' => [
                    'mismatch' => true,
                    'quality' => 'none',
                    'reason' => 'title_no_overlap',
                ],
            ])
            ->create();

        $response = $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue', ['reason' => 'Staff override for testing'])
            ->assertOk()
            ->assertJsonPath('match.status', 'queued')
            ->assertJsonPath('match.hardSkipReason', null)
            ->assertJsonPath('match.forceQueuedBy', $staff->id)
            ->assertJsonPath('match.forceQueuedFromHardSkipReason', 'not_germany')
            ->assertJsonPath('match.softSignals.position.reason', 'title_no_overlap')
            ->assertJsonPath('match.listingSource', 'ausbildung.de')
            ->assertJsonPath('application.status', 'queued')
            ->assertJsonPath('application.site', 'ausbildung.de')
            ->assertJsonPath('application.userId', $candidate->id)
            ->assertJsonPath('application.listingId', $listing->id);

        $match->refresh();
        $this->assertSame(MatchStatus::Queued, $match->status);
        $this->assertNull($match->hard_skip_reason);
        $this->assertSame(MatchHardSkipReason::NotGermany, $match->force_queued_from_hard_skip_reason);
        $this->assertSame($staff->id, $match->force_queued_by);
        $this->assertNotNull($match->force_queued_at);
        $this->assertSame('Staff override for testing', $match->force_queue_reason);
        $this->assertNotNull($match->queued_at);
        $this->assertSame('Staff override for testing', $response->json('match.forceQueueReason'));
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

    public function test_staff_can_force_queue_path_type_skip(): void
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
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue', ['reason' => 'Staff override for testing'])
            ->assertOk()
            ->assertJsonPath('match.status', 'queued')
            ->assertJsonPath('match.hardSkipReason', null)
            ->assertJsonPath('match.forceQueuedFromHardSkipReason', 'path_type')
            ->assertJsonPath('application.status', 'queued');

        $this->assertSame(MatchStatus::Queued, $match->fresh()->status);
        $this->assertSame(1, Application::query()->count());
    }

    /**
     * @return array<string, array{0: MatchHardSkipReason}>
     */
    public static function criticalHardSkipProvider(): array
    {
        return [
            'off_path' => [MatchHardSkipReason::OffPath],
            'industry' => [MatchHardSkipReason::Industry],
            'education' => [MatchHardSkipReason::Education],
            'occupation' => [MatchHardSkipReason::Occupation],
        ];
    }

    #[DataProvider('criticalHardSkipProvider')]
    public function test_staff_cannot_force_queue_critical_hard_skips(MatchHardSkipReason $reason): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $listing = Listing::factory()->forSource('ausbildung.de')->create([
            'title' => 'IT Ausbildung',
            'category' => 'IT',
            'apply_url' => 'https://karriere.employer.test/jobs/it/apply',
        ]);

        $match = CandidateListingMatch::factory()
            ->for($candidate)
            ->for($listing)
            ->hardSkip($reason)
            ->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue', ['reason' => 'Staff override for testing'])
            ->assertForbidden()
            ->assertJsonPath('code', 'force_queue_hard_skip_blocked')
            ->assertJsonPath('hardSkipReason', $reason->value);

        $match->refresh();
        $this->assertSame(MatchStatus::Skipped, $match->status);
        $this->assertSame($reason, $match->hard_skip_reason);
        $this->assertNull($match->force_queued_at);
        $this->assertSame(0, Application::query()->count());
    }

    #[DataProvider('criticalHardSkipProvider')]
    public function test_admin_can_force_queue_critical_hard_skips_with_audit(MatchHardSkipReason $reason): void
    {
        $admin = User::factory()->admin()->create();
        $candidate = User::factory()->create();
        $listing = Listing::factory()->forSource('ausbildung.de')->create([
            'title' => 'IT Ausbildung',
            'category' => 'IT',
            'apply_url' => 'https://karriere.employer.test/jobs/it/apply',
        ]);

        $match = CandidateListingMatch::factory()
            ->for($candidate)
            ->for($listing)
            ->hardSkip($reason)
            ->create();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue', ['reason' => 'Admin override approved'])
            ->assertOk()
            ->assertJsonPath('match.status', 'queued')
            ->assertJsonPath('match.hardSkipReason', null)
            ->assertJsonPath('match.forceQueuedBy', $admin->id)
            ->assertJsonPath('match.forceQueuedFromHardSkipReason', $reason->value)
            ->assertJsonPath('match.forceQueueReason', 'Admin override approved')
            ->assertJsonPath('application.status', 'queued');

        $match->refresh();
        $this->assertSame(MatchStatus::Queued, $match->status);
        $this->assertNull($match->hard_skip_reason);
        $this->assertSame($reason, $match->force_queued_from_hard_skip_reason);
        $this->assertSame($admin->id, $match->force_queued_by);
        $this->assertSame('Admin override approved', $match->force_queue_reason);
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
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue', ['reason' => 'Staff override for testing'])
            ->assertOk();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue', ['reason' => 'Staff override for testing'])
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
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue', ['reason' => 'Staff override for testing'])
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
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue', ['reason' => 'Staff override for testing'])
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_guest_cannot_force_queue(): void
    {
        $match = CandidateListingMatch::factory()->hardSkip()->create();

        $this->postJson('/api/v1/matches/'.$match->id.'/force-queue', ['reason' => 'Staff override for testing'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'invalid_credentials');
    }

    public function test_unknown_match_returns_404(): void
    {
        $staff = User::factory()->staff()->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/999999/force-queue', ['reason' => 'Staff override for testing'])
            ->assertNotFound();
    }

    public function test_admin_can_force_queue_skipped_match(): void
    {
        $admin = User::factory()->admin()->create();
        $candidate = User::factory()->create();
        $match = CandidateListingMatch::factory()
            ->for($candidate)
            ->hardSkip(MatchHardSkipReason::PathType)
            ->create();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue', ['reason' => 'Staff override for testing'])
            ->assertOk()
            ->assertJsonPath('match.forceQueuedBy', $admin->id)
            ->assertJsonPath('match.forceQueuedFromHardSkipReason', 'path_type')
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
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue', ['reason' => 'Staff override for testing'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'board_only_apply_url')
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
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue', ['reason' => 'Staff override for testing'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'homepage_only_apply_url')
            ->assertJsonPath('message', 'Only matches with a direct company apply page can be queued - homepage-only links are not enough.');
    }

    public function test_force_queue_requires_reason(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create();
        $listing = Listing::factory()->forSource('ausbildung.de')->create([
            'title' => 'Ausbildung MFA',
            'category' => 'mfa',
        ]);
        $match = CandidateListingMatch::factory()
            ->for($candidate)
            ->for($listing)
            ->hardSkip(MatchHardSkipReason::PathType)
            ->create();

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/'.$match->id.'/force-queue', ['reason' => '  '])
            ->assertStatus(422)
            ->assertJsonPath('code', 'force_queue_reason_required');
    }
}
