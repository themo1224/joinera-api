<?php

namespace Tests\Feature;

use App\Enums\ApprovalStatus;
use App\Enums\ListingKind;
use App\Enums\MailboxState;
use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Models\CandidateListingMatch;
use App\Models\CvAsset;
use App\Models\Listing;
use App\Models\MailboxIdentity;
use App\Models\Profile;
use App\Models\User;
use App\Jobs\PrepareApplicationDocsJob;
use App\Services\ApproveReviewMatch;
use App\Services\MarkMatchNotAFit;
use App\Services\UpsertCandidateListingMatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MatchFiltersPo7Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([PrepareApplicationDocsJob::class]);
    }

    public function test_dual_bachelor_skipped_for_ausbildung_only_profile(): void
    {
        $staff = User::factory()->staff()->create();
        $applicant = $this->eligibleApplicant($staff, pathTypes: ['ausbildung']);
        $listing = Listing::factory()->create([
            'kind' => ListingKind::Ausbildung,
            'title' => 'Duales Studium MFA Bachelor',
            'category' => 'mfa',
            'country' => 'DE',
            'education_requirement' => null,
            'apply_url' => 'https://karriere.employer.test/jobs/dual/apply',
        ]);

        $match = app(UpsertCandidateListingMatch::class)->handle($applicant, $listing);

        $this->assertNotNull($match);
        $this->assertSame(MatchStatus::Skipped, $match->status);
        $this->assertSame(MatchHardSkipReason::PathType, $match->hard_skip_reason);
    }

    public function test_exclusion_keyword_skips_listing(): void
    {
        $staff = User::factory()->staff()->create();
        $applicant = $this->eligibleApplicant($staff, pathTypes: ['ausbildung', 'job'], keywords: ['marketing']);
        $listing = Listing::factory()->create([
            'kind' => ListingKind::Ausbildung,
            'title' => 'Ausbildung MFA Marketing',
            'category' => 'mfa',
            'country' => 'DE',
            'apply_url' => 'https://karriere.employer.test/jobs/mfa/apply',
        ]);

        $match = app(UpsertCandidateListingMatch::class)->handle($applicant, $listing);

        $this->assertNotNull($match);
        $this->assertSame(MatchStatus::Skipped, $match->status);
        $this->assertSame(MatchHardSkipReason::ExclusionKeyword, $match->hard_skip_reason);
    }

    public function test_null_category_on_path_title_infers_and_proposes(): void
    {
        $staff = User::factory()->staff()->create();
        $applicant = $this->eligibleApplicant($staff, pathTypes: ['job', 'ausbildung']);
        $listing = Listing::factory()->create([
            'kind' => ListingKind::Job,
            'title' => 'Ausbildung MFA (m/w/d)',
            'category' => null,
            'country' => 'DE',
            'apply_url' => 'https://karriere.employer.test/jobs/mfa/apply',
        ]);

        $match = app(UpsertCandidateListingMatch::class)->handle($applicant, $listing);

        $this->assertNotNull($match);
        $this->assertSame(MatchStatus::Proposed, $match->status);
        $this->assertNull($match->hard_skip_reason);
        $this->assertSame('mfa', $listing->fresh()?->category);
    }

    public function test_queue_selected_rejects_review_matches(): void
    {
        $staff = User::factory()->staff()->create();
        $applicant = $this->eligibleApplicant($staff, pathTypes: ['job']);
        $listing = Listing::factory()->forSource('azubiyo')->create([
            'kind' => ListingKind::Job,
            'title' => 'Ausbildung MFA (m/w/d)',
            'category' => 'mfa',
            'country' => 'DE',
            'apply_url' => 'https://karriere.firma.example.test/apply',
            'url' => 'https://www.azubiyo.de/stellen/x',
        ]);

        $match = CandidateListingMatch::factory()
            ->for($applicant)
            ->for($listing)
            ->create([
                'status' => MatchStatus::Review,
                'hard_skip_reason' => null,
                'rank_score' => 80,
            ]);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/queue-selected', [
                'userId' => $applicant->id,
                'matchIds' => [$match->id],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'match_not_proposed');
    }

    public function test_approve_review_then_queue_works(): void
    {
        $staff = User::factory()->staff()->create();
        $applicant = $this->eligibleApplicant($staff, pathTypes: ['job']);
        $listing = Listing::factory()->forSource('azubiyo')->create([
            'kind' => ListingKind::Job,
            'title' => 'Ausbildung MFA (m/w/d)',
            'category' => 'mfa',
            'country' => 'DE',
            'apply_url' => 'https://karriere.firma.example.test/apply',
            'url' => 'https://www.azubiyo.de/stellen/y',
        ]);

        $match = CandidateListingMatch::factory()
            ->for($applicant)
            ->for($listing)
            ->create([
                'status' => MatchStatus::Review,
                'hard_skip_reason' => null,
                'rank_score' => 80,
            ]);
        $this->assertSame(MatchStatus::Review, $match->status);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/'.$match->id.'/approve-review')
            ->assertOk()
            ->assertJsonPath('match.status', 'proposed');

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/queue-selected', [
                'userId' => $applicant->id,
                'matchIds' => [$match->id],
            ])
            ->assertOk();

        $this->assertSame(MatchStatus::Queued, $match->fresh()->status);
    }

    public function test_not_a_fit_is_sticky_on_rematch(): void
    {
        $staff = User::factory()->staff()->create();
        $applicant = $this->eligibleApplicant($staff, pathTypes: ['job', 'ausbildung']);
        $listing = Listing::factory()->create([
            'kind' => ListingKind::Job,
            'title' => 'Ausbildung MFA (m/w/d)',
            'category' => 'mfa',
            'country' => 'DE',
            'apply_url' => 'https://karriere.employer.test/jobs/mfa/apply',
        ]);

        $match = app(UpsertCandidateListingMatch::class)->handle($applicant, $listing);
        $this->assertSame(MatchStatus::Proposed, $match?->status);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/matches/'.$match->id.'/not-a-fit')
            ->assertOk()
            ->assertJsonPath('match.status', 'skipped')
            ->assertJsonPath('match.hardSkipReason', 'not_a_fit');

        $again = app(UpsertCandidateListingMatch::class)->handle($applicant, $listing);
        $this->assertSame(MatchStatus::Skipped, $again?->status);
        $this->assertSame(MatchHardSkipReason::NotAFit, $again?->hard_skip_reason);
        $this->assertSame(1, CandidateListingMatch::query()->count());
    }

    public function test_mark_and_approve_services_guard_status(): void
    {
        $match = CandidateListingMatch::factory()->queued()->create();

        $this->expectException(\App\Exceptions\MatchNotRejectableException::class);
        app(MarkMatchNotAFit::class)->handle($match);
    }

    public function test_approve_review_rejects_proposed(): void
    {
        $match = CandidateListingMatch::factory()->proposed()->create();

        $this->expectException(\App\Exceptions\MatchNotInReviewException::class);
        app(ApproveReviewMatch::class)->handle($match);
    }

    public function test_approve_review_skips_when_company_apply_url_missing(): void
    {
        $listing = Listing::factory()->forSource('azubiyo')->create([
            'url' => 'https://www.azubiyo.de/stellenanzeigen/board-only/',
            'apply_url' => null,
        ]);
        $match = CandidateListingMatch::factory()
            ->for($listing)
            ->create([
                'status' => MatchStatus::Review,
                'hard_skip_reason' => null,
            ]);

        $updated = app(ApproveReviewMatch::class)->handle($match);

        $this->assertSame(MatchStatus::Skipped, $updated->status);
        $this->assertSame(MatchHardSkipReason::MissingCompanyApplyUrl, $updated->hard_skip_reason);
    }

    /**
     * @param  list<string>  $pathTypes
     * @param  list<string>  $keywords
     */
    private function eligibleApplicant(User $approver, array $pathTypes, array $keywords = []): User
    {
        $applicant = User::factory()->create();
        /** @var Profile $profile */
        $profile = $applicant->ensureProfile();
        $profile->fill([
            'industry' => 'mfa',
            'city' => 'Berlin',
            'province' => 'BE',
            'language' => 'de',
            'education' => 'Abitur',
            'desired_path_types' => $pathTypes,
            'exclusion_keywords' => $keywords === [] ? null : $keywords,
        ]);
        $profile->syncDesiredPathFromTypes($pathTypes);
        $profile->approval = ApprovalStatus::Approved;
        $profile->approved_by = $approver->id;
        $profile->approved_at = now();
        $profile->save();

        CvAsset::factory()->for($applicant)->create();
        MailboxIdentity::factory()->for($applicant)->ready()->create([
            'domain' => 'gmx.de',
            'address' => 'po7.'.uniqid('', true).'@gmx.de',
            'state' => MailboxState::Ready,
        ]);

        return $applicant->fresh(['profile', 'cvAsset', 'mailboxIdentity']) ?? $applicant;
    }
}
