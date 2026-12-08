<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\ApprovalStatus;
use App\Enums\MailboxState;
use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Events\ApplicationStatusChanged;
use App\Jobs\PrepareApplicationDocsJob;
use App\Models\Application;
use App\Models\CandidateListingMatch;
use App\Models\CvAsset;
use App\Models\Listing;
use App\Models\MailboxIdentity;
use App\Models\Profile;
use App\Models\User;
use App\Services\CreateQueuedApplicationFromMatch;
use App\Services\UpsertCandidateListingMatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CreateQueuedApplicationFromMatchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'joinera.mailbox.mode' => 'gmx_manual',
            'joinera.mailbox.driver' => 'fake',
            'joinera.mailbox.allowed_hosts' => ['gmx.de', 'gmx.net'],
            'joinera.sites.v1' => ['stepstone'],
            'joinera.queues.match' => 'match',
        ]);

        // P0-12 asserts stay on queued; docs prepare is covered in PrepareApplicationDocsTest.
        Queue::fake([PrepareApplicationDocsJob::class]);
    }

    public function test_promoting_to_queued_dispatches_docs_job_once(): void
    {
        $staff = User::factory()->staff()->create();
        $applicant = $this->createEligibleApplicant($staff);
        $listing = $this->createHardPassListing();

        $match = CandidateListingMatch::factory()
            ->for($applicant)
            ->for($listing)
            ->queued()
            ->create();

        Application::factory()
            ->forMatch($match)
            ->matched()
            ->create();

        $application = app(CreateQueuedApplicationFromMatch::class)->handle($match);
        $this->assertNotNull($application);

        Queue::assertPushed(PrepareApplicationDocsJob::class, function (PrepareApplicationDocsJob $job) use ($application): bool {
            return $job->applicationId === $application->id;
        });

        app(CreateQueuedApplicationFromMatch::class)->handle($match);

        Queue::assertPushed(PrepareApplicationDocsJob::class, 1);
    }

    public function test_eligible_upsert_stays_proposed_without_application(): void
    {
        Event::fake([ApplicationStatusChanged::class]);

        $staff = User::factory()->staff()->create();
        $applicant = $this->createEligibleApplicant($staff);
        $listing = Listing::factory()->forSource('ausbildung.de')->create([
            'category' => 'IT',
            'country' => 'DE',
            'education_requirement' => null,
            'city' => 'Berlin',
            'language_requirement' => null,
        ]);

        $match = app(UpsertCandidateListingMatch::class)->handle($applicant, $listing);

        $this->assertNotNull($match);
        $this->assertSame(MatchStatus::Proposed, $match->status);
        $this->assertSame(0, Application::query()->count());
        Event::assertNotDispatched(ApplicationStatusChanged::class);
    }

    public function test_repeat_proposed_upsert_creates_no_application(): void
    {
        Event::fake([ApplicationStatusChanged::class]);

        $staff = User::factory()->staff()->create();
        $applicant = $this->createEligibleApplicant($staff);
        $listing = $this->createHardPassListing();

        app(UpsertCandidateListingMatch::class)->handle($applicant, $listing);
        app(UpsertCandidateListingMatch::class)->handle($applicant, $listing);

        $this->assertSame(1, CandidateListingMatch::query()->count());
        $this->assertSame(MatchStatus::Proposed, CandidateListingMatch::query()->value('status'));
        $this->assertSame(0, Application::query()->count());
        Event::assertNotDispatched(ApplicationStatusChanged::class);
    }

    public function test_hard_skipped_match_creates_no_application(): void
    {
        $staff = User::factory()->staff()->create();
        $applicant = $this->createEligibleApplicant($staff);
        $listing = Listing::factory()->create([
            'category' => 'Nursing',
            'country' => 'DE',
            'education_requirement' => null,
            'city' => 'Berlin',
            'language_requirement' => null,
        ]);

        $match = app(UpsertCandidateListingMatch::class)->handle($applicant, $listing);

        $this->assertNotNull($match);
        $this->assertSame(MatchStatus::Skipped, $match->status);
        $this->assertSame(MatchHardSkipReason::Industry, $match->hard_skip_reason);
        $this->assertSame(0, Application::query()->count());

        $fromService = app(CreateQueuedApplicationFromMatch::class)->handle($match);
        $this->assertNull($fromService);
        $this->assertSame(0, Application::query()->count());
    }

    public function test_soft_mismatch_stays_proposed_without_application(): void
    {
        $staff = User::factory()->staff()->create();
        $applicant = $this->createEligibleApplicant($staff, language: 'fa', city: 'Berlin');
        $profile = $applicant->profile;
        $this->assertNotNull($profile);
        $profile->preferred_occupation = 'Full-Stack Entwickler';
        $profile->save();
        $applicant->unsetRelation('profile');

        $listing = Listing::factory()->forSource('azubiyo')->create([
            'title' => 'Koch in der Systemküche',
            'category' => 'IT',
            'country' => 'DE',
            'education_requirement' => null,
            'city' => 'Berlin',
            'language_requirement' => 'de C1',
        ]);

        $match = app(UpsertCandidateListingMatch::class)->handle($applicant->fresh(), $listing);

        $this->assertNotNull($match);
        $this->assertSame(MatchStatus::Proposed, $match->status);
        $this->assertIsArray($match->soft_signals);
        $this->assertSame('none', $match->soft_signals['position']['quality'] ?? null);
        $this->assertSame(0, Application::query()->count());
    }

    public function test_force_queued_match_fixture_creates_application_via_shared_service(): void
    {
        Event::fake([ApplicationStatusChanged::class]);

        $staff = User::factory()->staff()->create();
        $applicant = User::factory()->create();
        $listing = Listing::factory()->forSource('stepstone')->create();

        $match = CandidateListingMatch::factory()
            ->for($applicant)
            ->for($listing)
            ->forceQueuedBy($staff)
            ->create();

        $application = app(CreateQueuedApplicationFromMatch::class)->handle($match);

        $this->assertNotNull($application);
        $this->assertSame(ApplicationStatus::Queued, $application->status);
        $this->assertSame($match->id, $application->candidate_listing_match_id);
        $this->assertSame('stepstone', $application->site);
        $this->assertSame(1, Application::query()->count());

        Event::assertDispatched(ApplicationStatusChanged::class, function (ApplicationStatusChanged $event) use ($application): bool {
            return $event->applicationId === $application->id
                && $event->from === ApplicationStatus::Matched->value
                && $event->to === ApplicationStatus::Queued->value;
        });
    }

    public function test_existing_matched_application_is_promoted_once(): void
    {
        Event::fake([ApplicationStatusChanged::class]);

        $staff = User::factory()->staff()->create();
        $applicant = $this->createEligibleApplicant($staff);
        $listing = $this->createHardPassListing();

        $match = CandidateListingMatch::factory()
            ->for($applicant)
            ->for($listing)
            ->queued()
            ->create();

        $existing = Application::factory()
            ->forMatch($match)
            ->matched()
            ->create();

        $first = app(CreateQueuedApplicationFromMatch::class)->handle($match);
        $second = app(CreateQueuedApplicationFromMatch::class)->handle($match);

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertSame($existing->id, $first->id);
        $this->assertSame($existing->id, $second->id);
        $this->assertSame(ApplicationStatus::Queued, $second->status);
        $this->assertSame(1, Application::query()->count());

        Event::assertDispatchedTimes(ApplicationStatusChanged::class, 1);
    }

    public function test_later_pipeline_status_is_not_regressed(): void
    {
        Event::fake([ApplicationStatusChanged::class]);

        $staff = User::factory()->staff()->create();
        $applicant = $this->createEligibleApplicant($staff);
        $listing = $this->createHardPassListing();

        $match = CandidateListingMatch::factory()
            ->for($applicant)
            ->for($listing)
            ->queued()
            ->create();

        Application::factory()
            ->forMatch($match)
            ->preparingDocs()
            ->create();

        $application = app(CreateQueuedApplicationFromMatch::class)->handle($match);

        $this->assertNotNull($application);
        $this->assertSame(ApplicationStatus::PreparingDocs, $application->status);
        Event::assertNotDispatched(ApplicationStatusChanged::class);
    }

    private function createHardPassListing(): Listing
    {
        return Listing::factory()->create([
            'category' => 'IT',
            'country' => 'DE',
            'education_requirement' => null,
            'city' => 'Berlin',
            'language_requirement' => null,
        ]);
    }

    private function createEligibleApplicant(
        User $approver,
        string $language = 'de',
        string $city = 'Berlin',
    ): User {
        $applicant = User::factory()->create(['name' => 'Eligible Candidate']);

        /** @var Profile $profile */
        $profile = $applicant->ensureProfile();
        $profile->fill([
            'industry' => 'IT',
            'city' => $city,
            'province' => 'BE',
            'language' => $language,
            'education' => 'Abitur',
            'desired_path' => 'either',
        ]);
        $profile->approval = ApprovalStatus::Approved;
        $profile->approved_by = $approver->id;
        $profile->approved_at = now();
        $profile->save();

        CvAsset::factory()->for($applicant)->create();

        MailboxIdentity::factory()
            ->for($applicant)
            ->ready()
            ->create([
                'domain' => 'gmx.de',
                'address' => 'eligible.candidate.'.uniqid('', true).'@gmx.de',
                'state' => MailboxState::Ready,
            ]);

        return $applicant->fresh(['profile', 'cvAsset', 'mailboxIdentity']) ?? $applicant;
    }
}
