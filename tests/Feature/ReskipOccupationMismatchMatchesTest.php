<?php

namespace Tests\Feature;

use App\Enums\ApprovalStatus;
use App\Enums\MailboxState;
use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Models\CandidateListingMatch;
use App\Models\CvAsset;
use App\Models\Listing;
use App\Models\MailboxIdentity;
use App\Models\Profile;
use App\Models\User;
use App\Services\ReskipOccupationMismatchMatches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ReskipOccupationMismatchMatchesTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_reskips_proposed_occupation_none_matches(): void
    {
        $staff = User::factory()->staff()->create();
        $applicant = $this->createEligibleApplicant($staff, preferredOccupation: 'MFA');

        $badListing = Listing::factory()->create([
            'title' => 'Koch in der Systemküche',
            'category' => 'mfa',
            'country' => 'DE',
            'education_requirement' => null,
            'apply_url' => 'https://karriere.employer.test/jobs/koch/apply',
        ]);
        $goodListing = Listing::factory()->create([
            'title' => 'Ausbildung MFA (m/w/d)',
            'category' => 'mfa',
            'country' => 'DE',
            'education_requirement' => null,
            'apply_url' => 'https://karriere.employer.test/jobs/mfa/apply',
        ]);

        $bad = CandidateListingMatch::factory()
            ->for($applicant)
            ->for($badListing)
            ->proposed()
            ->withSoftSignals([
                'position' => [
                    'mismatch' => true,
                    'quality' => 'none',
                    'preferred_occupation' => 'mfa',
                    'reason' => 'title_no_overlap',
                ],
            ])
            ->create();

        $good = CandidateListingMatch::factory()
            ->for($applicant)
            ->for($goodListing)
            ->proposed()
            ->withSoftSignals([
                'position' => [
                    'mismatch' => false,
                    'quality' => 'strong',
                    'preferred_occupation' => 'mfa',
                    'reason' => 'title_strong_match',
                ],
            ])
            ->create();

        $exit = Artisan::call('matches:reskip-occupation-mismatch');

        $this->assertSame(0, $exit);

        $bad->refresh();
        $good->refresh();

        $this->assertSame(MatchStatus::Skipped, $bad->status);
        $this->assertSame(MatchHardSkipReason::Occupation, $bad->hard_skip_reason);
        $this->assertSame(MatchStatus::Proposed, $good->status);
        $this->assertNull($good->hard_skip_reason);
        $this->assertSame(0, app(ReskipOccupationMismatchMatches::class)->handle($applicant->id));
    }

    private function createEligibleApplicant(User $approver, ?string $preferredOccupation = null): User
    {
        $applicant = User::factory()->create(['name' => 'Reskip Candidate']);

        /** @var Profile $profile */
        $profile = $applicant->ensureProfile();
        $profile->fill([
            'industry' => 'mfa',
            'city' => 'Berlin',
            'province' => 'BE',
            'language' => 'de',
            'education' => 'Abitur',
            'desired_path' => 'either',
            'preferred_occupation' => $preferredOccupation,
            'approval' => ApprovalStatus::Approved,
            'approved_by' => $approver->id,
            'approved_at' => now(),
        ]);
        $profile->save();

        CvAsset::factory()->for($applicant)->create();
        MailboxIdentity::factory()->for($applicant)->ready()->create([
            'domain' => 'gmx.de',
            'address' => 'reskip.'.uniqid('', true).'@gmx.de',
            'state' => MailboxState::Ready,
        ]);

        return $applicant->fresh(['profile', 'cvAsset', 'mailboxIdentity']) ?? $applicant;
    }
}
