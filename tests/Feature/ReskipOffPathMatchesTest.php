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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReskipOffPathMatchesTest extends TestCase
{
    use RefreshDatabase;

    public function test_reskip_off_path_command_skips_proposed_off_path_matches(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = $this->createEligibleApplicant($staff);

        $offPath = Listing::factory()->create([
            'title' => 'Ausbildung zum Straßenbauer (m/w/d)',
            'category' => null,
            'country' => 'DE',
            'apply_url' => 'https://karriere.employer.test/jobs/strasse/apply',
        ]);
        $onPath = Listing::factory()->create([
            'title' => 'Ausbildung MFA (m/w/d)',
            'category' => 'mfa',
            'country' => 'DE',
            'apply_url' => 'https://karriere.employer.test/jobs/mfa/apply',
        ]);

        $offMatch = CandidateListingMatch::factory()
            ->for($candidate)
            ->for($offPath)
            ->proposed()
            ->create();
        $onMatch = CandidateListingMatch::factory()
            ->for($candidate)
            ->for($onPath)
            ->proposed()
            ->create();

        $this->artisan('matches:reskip-off-path')
            ->assertSuccessful();

        $offMatch->refresh();
        $onMatch->refresh();

        $this->assertSame(MatchStatus::Skipped, $offMatch->status);
        $this->assertSame(MatchHardSkipReason::OffPath, $offMatch->hard_skip_reason);
        $this->assertSame(MatchStatus::Proposed, $onMatch->status);
    }

    private function createEligibleApplicant(User $approver): User
    {
        $applicant = User::factory()->create(['name' => 'OffPath Reskip Candidate']);

        /** @var Profile $profile */
        $profile = $applicant->ensureProfile();
        $profile->fill([
            'industry' => 'mfa',
            'city' => 'Berlin',
            'province' => 'BE',
            'language' => 'de',
            'education' => 'Abitur',
            'desired_path' => 'either',
            'preferred_occupation' => 'MFA',
            'approval' => ApprovalStatus::Approved,
            'approved_by' => $approver->id,
            'approved_at' => now(),
        ]);
        $profile->save();

        CvAsset::factory()->for($applicant)->create();
        MailboxIdentity::factory()->for($applicant)->ready()->create([
            'domain' => 'gmx.de',
            'address' => 'offpath.'.uniqid('', true).'@gmx.de',
            'state' => MailboxState::Ready,
        ]);

        return $applicant->fresh(['profile', 'cvAsset', 'mailboxIdentity']) ?? $applicant;
    }
}
