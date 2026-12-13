<?php

namespace Tests\Feature;

use App\Enums\ApplyAttemptKind;
use App\Enums\DocArtifactKind;
use App\Enums\DocsFailureCode;
use App\Enums\MatchHardSkipReason;
use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Models\CandidateListingMatch;
use App\Models\DocArtifact;
use App\Models\Listing;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffApplicationShowTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_shows_application_with_ops_payload(): void
    {
        $staff = User::factory()->staff()->create();
        $candidate = User::factory()->create([
            'name' => 'Show Applicant',
            'email' => 'show.applicant@example.test',
        ]);
        $listing = Listing::factory()->forSource('ausbildung.de')->create([
            'title' => 'IT Ausbildung',
            'city' => 'Berlin',
        ]);
        $match = CandidateListingMatch::factory()
            ->for($candidate)
            ->for($listing)
            ->hardSkip(MatchHardSkipReason::NotGermany)
            ->create();

        $application = Application::factory()
            ->for($candidate)
            ->for($listing)
            ->forMatch($match)
            ->preparingDocs()
            ->create([
                'docs_failure_code' => DocsFailureCode::CategoryUnknown->value,
            ]);

        DocArtifact::factory()->cv()->create(['application_id' => $application->id]);
        DocArtifact::factory()->cover()->create(['application_id' => $application->id]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applications/'.$application->id)
            ->assertOk()
            ->assertJsonPath('id', $application->id)
            ->assertJsonPath('status', 'preparing_docs')
            ->assertJsonPath('site', 'ausbildung.de')
            ->assertJsonPath('userId', $candidate->id)
            ->assertJsonPath('userName', 'Show Applicant')
            ->assertJsonPath('userEmail', 'show.applicant@example.test')
            ->assertJsonPath('listingId', $listing->id)
            ->assertJsonPath('listingTitle', 'IT Ausbildung')
            ->assertJsonPath('listingSource', 'ausbildung.de')
            ->assertJsonPath('listingCity', 'Berlin')
            ->assertJsonPath('candidateListingMatchId', $match->id)
            ->assertJsonPath('matchStatus', 'skipped')
            ->assertJsonPath('hardSkipReason', 'not_germany')
            ->assertJsonPath('docsFailureCode', DocsFailureCode::CategoryUnknown->value)
            ->assertJsonPath('hasCv', true)
            ->assertJsonPath('hasCover', true)
            ->assertJsonPath('attempts', [])
            ->assertJsonStructure(['updatedAt', 'attempts']);
    }

    public function test_show_includes_capped_attempts_newest_first(): void
    {
        $staff = User::factory()->staff()->create();
        $application = Application::factory()->applying()->create();

        ApplyAttempt::factory()->retryable('old')->create([
            'application_id' => $application->id,
            'created_at' => now()->subMinutes(5),
        ]);
        ApplyAttempt::factory()->hardFail('identity_mismatch')->create([
            'application_id' => $application->id,
            'created_at' => now()->subMinute(),
        ]);
        ApplyAttempt::factory()->challenge('captcha')->create([
            'application_id' => $application->id,
            'created_at' => now(),
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applications/'.$application->id)
            ->assertOk()
            ->assertJsonCount(3, 'attempts')
            ->assertJsonPath('attempts.0.kind', ApplyAttemptKind::Challenge->value)
            ->assertJsonPath('attempts.0.stopReason', 'captcha')
            ->assertJsonPath('attempts.0.failureCode', 'captcha')
            ->assertJsonPath('attempts.0.failureLabel', 'Captcha blocked the apply — Staff must finish')
            ->assertJsonPath('attempts.1.kind', ApplyAttemptKind::HardFail->value)
            ->assertJsonPath('attempts.1.failureCode', 'identity_mismatch')
            ->assertJsonPath('attempts.2.kind', ApplyAttemptKind::Retryable->value)
            ->assertJsonStructure([
                'attempts' => [['kind', 'stopReason', 'createdAt']],
            ]);
    }

    public function test_admin_can_show_application(): void
    {
        $admin = User::factory()->admin()->create();
        $application = Application::factory()->queued()->create();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/applications/'.$application->id)
            ->assertOk()
            ->assertJsonPath('id', $application->id)
            ->assertJsonPath('status', 'queued');
    }

    public function test_show_exposes_phase0_scene_fields_from_form_plan(): void
    {
        $staff = User::factory()->staff()->create();
        $application = Application::factory()->applying()->create();

        ApplyAttempt::factory()->retryable('ats_handoff_unadopted')->create([
            'application_id' => $application->id,
            'form_plan' => [
                'stop_scene' => 'external_ats',
                'scene' => 'external_ats',
                'last_cta' => 'Apply now',
                'agent_host' => 'career5.successfactors.eu',
                'apply_handoff_url' => 'https://career5.successfactors.eu/career?career_job_req_id=59226',
                'ats_hint' => 'successfactors',
                'funnel' => [
                    'reached' => ['landing', 'entry_cta', 'ats_adopt'],
                    'drop_stage' => 'form_ready',
                    'stop_scene' => 'external_ats',
                ],
                'open_targets' => [
                    ['url' => 'https://career5.successfactors.eu/career?career_job_req_id=59226', 'kind' => 'page'],
                ],
                'ai_total' => [
                    'budget_used' => 4,
                    'budget_max' => 24,
                    'agent_turn_enabled' => true,
                ],
            ],
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applications/'.$application->id)
            ->assertOk()
            ->assertJsonPath('attempts.0.stopReason', 'ats_handoff_unadopted')
            ->assertJsonPath('attempts.0.failureCode', 'ats_handoff_unadopted')
            ->assertJsonPath('attempts.0.stopScene', 'external_ats')
            ->assertJsonPath('attempts.0.lastCtaLabel', 'Apply now')
            ->assertJsonPath('attempts.0.agentHost', 'career5.successfactors.eu')
            ->assertJsonPath(
                'attempts.0.applyHandoffUrl',
                'https://career5.successfactors.eu/career?career_job_req_id=59226',
            )
            ->assertJsonPath('attempts.0.funnelDropStage', 'form_ready')
            ->assertJsonPath('attempts.0.funnelReached.0', 'landing')
            ->assertJsonPath('attempts.0.aiBudgetUsed', 4)
            ->assertJsonPath('attempts.0.aiBudgetMax', 24)
            ->assertJsonPath(
                'attempts.0.openTargets.0.url',
                'https://career5.successfactors.eu/career?career_job_req_id=59226',
            )
            ->assertJsonPath(
                'currentApplyUrl',
                'https://career5.successfactors.eu/career?career_job_req_id=59226',
            );
    }

    public function test_show_missing_application_is_404(): void
    {
        $staff = User::factory()->staff()->create();

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applications/999999')
            ->assertNotFound();
    }

    public function test_user_role_cannot_show_application(): void
    {
        $candidate = User::factory()->create();
        $application = Application::factory()->for($candidate)->queued()->create();

        $this->actingAs($candidate, 'sanctum')
            ->getJson('/api/v1/applications/'.$application->id)
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
    }

    public function test_guest_cannot_show_application(): void
    {
        $application = Application::factory()->queued()->create();

        $this->getJson('/api/v1/applications/'.$application->id)
            ->assertUnauthorized()
            ->assertJsonPath('code', 'invalid_credentials');
    }

    public function test_show_reports_docs_flags_and_failure_code(): void
    {
        $staff = User::factory()->staff()->create();
        $application = Application::factory()->applying()->create([
            'docs_failure_code' => DocsFailureCode::MissingBaseCv->value,
        ]);

        DocArtifact::factory()->create([
            'application_id' => $application->id,
            'kind' => DocArtifactKind::Cover,
        ]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/applications/'.$application->id)
            ->assertOk()
            ->assertJsonPath('status', 'applying')
            ->assertJsonPath('docsFailureCode', DocsFailureCode::MissingBaseCv->value)
            ->assertJsonPath('hasCv', false)
            ->assertJsonPath('hasCover', true);
    }
}
