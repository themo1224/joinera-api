<?php

namespace Tests\Unit;

use App\Enums\ApplicationStatus;
use App\Enums\ApplyAttemptKind;
use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Models\Listing;
use App\Models\User;
use App\Services\Apply\BuildModeBResumePayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BuildModeBResumePayloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_mid_flow_for_retryable_with_answers_all(): void
    {
        $application = $this->makeApplication();
        $attempt = ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'stuck_next_no_progress',
            'form_plan' => [
                'answers_all' => [
                    [
                        'field_id' => 'vorname',
                        'status' => 'mapped',
                        'value' => 'Ada',
                        'source' => 'candidate.name.first',
                    ],
                ],
                'steps' => [
                    ['step' => 1, 'action' => 'next', 'url' => 'https://karriere.example.test/apply'],
                    ['step' => 2, 'action' => 'stuck_next', 'url' => 'https://karriere.example.test/apply'],
                ],
                'wizard_signature' => 'wiz:2:Unterlagen',
            ],
        ]);

        $resume = (new BuildModeBResumePayload)->forApplication($application);

        $this->assertNotNull($resume);
        $this->assertSame('mid_flow', $resume['mode']);
        $this->assertSame($attempt->id, $resume['from_attempt_id']);
        $this->assertCount(1, $resume['answers_all']);
        $this->assertFalse($resume['submit_clicked']);
        $this->assertSame('wiz:2:Unterlagen', $resume['wizard_signature']);
        $this->assertSame(2, $resume['last_step_index']);
    }

    public function test_confirm_only_when_submit_clicked(): void
    {
        $application = $this->makeApplication();
        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'confirmation_not_found',
            'form_plan' => [
                'submit_clicked' => true,
                'answers_all' => [
                    ['field_id' => 'email', 'status' => 'mapped', 'value' => 'a@b.test'],
                ],
                'steps' => [
                    ['step' => 1, 'action' => 'final_submit', 'url' => 'https://karriere.example.test/apply'],
                ],
            ],
        ]);

        $resume = (new BuildModeBResumePayload)->forApplication($application);

        $this->assertNotNull($resume);
        $this->assertSame('confirm_only', $resume['mode']);
        $this->assertTrue($resume['submit_clicked']);
    }

    public function test_confirm_only_when_confirmation_ambiguous(): void
    {
        $application = $this->makeApplication();
        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'confirmation_ambiguous',
            'form_plan' => [
                'submit_clicked' => true,
                'answers_all' => [
                    ['field_id' => 'email', 'status' => 'mapped', 'value' => 'a@b.test'],
                ],
                'steps' => [
                    ['step' => 1, 'action' => 'final_submit', 'url' => 'https://karriere.example.test/apply'],
                ],
            ],
        ]);

        $resume = (new BuildModeBResumePayload)->forApplication($application);

        $this->assertNotNull($resume);
        $this->assertSame('confirm_only', $resume['mode']);
        $this->assertTrue($resume['submit_clicked']);
    }

    public function test_cold_starts_after_exhausted_confirm_only_loop(): void
    {
        $application = $this->makeApplication();
        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'confirmation_not_found',
            'form_plan' => [
                'submit_clicked' => true,
                'resume' => [
                    'enabled' => true,
                    'mode' => 'confirm_only',
                    'from_attempt_id' => 99,
                    'submit_guard' => true,
                ],
                'answers_all' => [],
                'steps' => [],
            ],
        ]);

        $this->assertNull((new BuildModeBResumePayload)->forApplication($application));
    }

    public function test_cold_starts_after_exhausted_confirm_only_ambiguous(): void
    {
        $application = $this->makeApplication();
        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'confirmation_ambiguous',
            'form_plan' => [
                'submit_clicked' => true,
                'resume' => [
                    'enabled' => true,
                    'mode' => 'confirm_only',
                    'from_attempt_id' => 101,
                    'submit_guard' => true,
                ],
                'answers_all' => [],
                'steps' => [],
            ],
        ]);

        $this->assertNull((new BuildModeBResumePayload)->forApplication($application));
    }

    public function test_cold_starts_after_confirm_only_form_validation(): void
    {
        $application = $this->makeApplication();
        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'form_validation',
            'form_plan' => [
                'submit_clicked' => true,
                'resume' => [
                    'enabled' => true,
                    'mode' => 'confirm_only',
                    'from_attempt_id' => 100,
                    'submit_guard' => true,
                ],
                'answers_all' => [],
                'steps' => [],
            ],
        ]);

        $this->assertNull((new BuildModeBResumePayload)->forApplication($application));
    }

    public function test_form_still_open_prefers_mid_flow_over_confirm_only(): void
    {
        $application = $this->makeApplication();
        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'form_still_open',
            'form_plan' => [
                'submit_clicked' => true,
                'answers_all' => [
                    ['field_id' => 'email', 'status' => 'mapped', 'value' => 'a@b.test'],
                ],
                'steps' => [
                    ['step' => 1, 'action' => 'final_submit', 'url' => 'https://jobs.example/apply'],
                ],
            ],
        ]);

        $resume = (new BuildModeBResumePayload)->forApplication($application);

        $this->assertNotNull($resume);
        $this->assertSame('mid_flow', $resume['mode']);
        $this->assertFalse($resume['submit_clicked']);
        $this->assertCount(1, $resume['answers_all']);
    }

    public function test_missing_info_after_absenden_cold_starts_not_confirm_only(): void
    {
        $application = $this->makeApplication();
        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::HardFail,
            'stop_reason' => 'missing_info:i30080',
            'form_plan' => [
                'submit_clicked' => true,
                'answers_all' => [
                    ['field_id' => 'email', 'status' => 'mapped', 'value' => 'a@b.test'],
                ],
                'steps' => [
                    ['step' => 1, 'action' => 'final_submit', 'url' => 'https://jobs.example/apply'],
                ],
            ],
        ]);

        $this->assertNull((new BuildModeBResumePayload)->forApplication($application));
    }

    public function test_cold_starts_after_confirm_only_other_blocker(): void
    {
        $application = $this->makeApplication();
        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::HardFail,
            'stop_reason' => 'other',
            'form_plan' => [
                'submit_clicked' => true,
                'resume' => [
                    'enabled' => true,
                    'mode' => 'confirm_only',
                    'from_attempt_id' => 643,
                    'submit_guard' => true,
                ],
                'answers_all' => [],
                'steps' => [],
            ],
        ]);

        $this->assertNull((new BuildModeBResumePayload)->forApplication($application));
    }

    public function test_omits_resume_for_missing_info_and_challenge(): void
    {
        $application = $this->makeApplication();

        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::HardFail,
            'stop_reason' => 'missing_info:Telefon',
            'form_plan' => [
                'answers_all' => [
                    ['field_id' => 'vorname', 'status' => 'mapped', 'value' => 'Ada'],
                ],
            ],
        ]);
        $this->assertNull((new BuildModeBResumePayload)->forApplication($application));

        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Challenge,
            'stop_reason' => 'captcha',
            'form_plan' => [
                'answers_all' => [
                    ['field_id' => 'vorname', 'status' => 'mapped', 'value' => 'Ada'],
                ],
                'block' => ['kind' => 'captcha'],
            ],
        ]);
        $this->assertNull((new BuildModeBResumePayload)->forApplication($application));
    }

    public function test_omits_resume_for_success_and_empty_plan(): void
    {
        $application = $this->makeApplication();

        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Success,
            'confirmation_reference' => 'ref-1',
            'form_plan' => [
                'answers_all' => [
                    ['field_id' => 'vorname', 'status' => 'mapped', 'value' => 'Ada'],
                ],
            ],
        ]);
        $this->assertNull((new BuildModeBResumePayload)->forApplication($application));

        $empty = $this->makeApplication();
        ApplyAttempt::factory()->create([
            'application_id' => $empty->id,
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'stuck_next_no_progress',
            'form_plan' => ['steps' => [['step' => 1, 'action' => 'stuck_next']]],
        ]);
        $this->assertNull((new BuildModeBResumePayload)->forApplication($empty));
    }

    public function test_latest_prior_attempt_wins(): void
    {
        $application = $this->makeApplication();
        ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'stuck_next_no_progress',
            'form_plan' => [
                'answers_all' => [
                    ['field_id' => 'old', 'status' => 'mapped', 'value' => '1'],
                ],
            ],
        ]);
        $newer = ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'step_nav_not_found',
            'form_plan' => [
                'answers_all' => [
                    ['field_id' => 'new', 'status' => 'mapped', 'value' => '2'],
                ],
            ],
        ]);

        $resume = (new BuildModeBResumePayload)->forApplication($application);

        $this->assertSame($newer->id, $resume['from_attempt_id']);
        $this->assertSame('new', $resume['answers_all'][0]['field_id']);
    }

    private function makeApplication(): Application
    {
        $user = User::factory()->create();
        $listing = Listing::factory()->forSource('azubiyo')->create([
            'apply_url' => 'https://karriere.example.test/apply',
        ]);

        return Application::factory()
            ->for($user)
            ->for($listing)
            ->create([
                'site' => 'azubiyo',
                'status' => ApplicationStatus::Applying,
            ]);
    }
}
