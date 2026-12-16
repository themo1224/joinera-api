<?php

namespace Tests\Unit;

use App\Enums\ApplyAttemptKind;
use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Models\Listing;
use App\Support\AtsHintFromUrl;
use App\Support\ModeBThankYouKpi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ModeBThankYouKpiTest extends TestCase
{
    use RefreshDatabase;

    public function test_snapshot_excludes_ineligible_stops_and_counts_confirmed_successes_only(): void
    {
        ApplyAttempt::factory()->success('thank-you-1')->create([
            'created_at' => now()->subDays(2),
            'form_plan' => ['confirmation' => ['detected' => true]],
        ]);

        ApplyAttempt::factory()->success(null)->create([
            'created_at' => now()->subDays(2),
            'form_plan' => ['confirmation' => ['detected' => true]],
        ]);

        ApplyAttempt::factory()->challenge('captcha')->create([
            'created_at' => now()->subDays(2),
            'form_plan' => ['block' => ['kind' => 'captcha']],
        ]);

        ApplyAttempt::factory()->hardFail('missing_info:telefon')->create([
            'created_at' => now()->subDays(1),
            'form_plan' => ['missing' => [['field_id' => 'telefon']]],
        ]);

        ApplyAttempt::factory()->hardFail('missing_company_apply_url')->create([
            'created_at' => now()->subDays(1),
        ]);

        ApplyAttempt::factory()->retryable('worker_timeout')->create([
            'created_at' => now()->subDays(10),
            'form_plan' => ['steps' => [['index' => 1]]],
        ]);

        $snapshot = (new ModeBThankYouKpi)->snapshot(7);

        $this->assertSame(4, $snapshot['eligibleAttempts']);
        $this->assertSame(1, $snapshot['thankYouSuccesses']);
        $this->assertSame(0.25, $snapshot['eligibleThankYouRate']);
        // Captcha challenge excluded from denominator: 1 success / (4 eligible - 1 captcha) = 0.3333
        $this->assertSame(1, $snapshot['captchaExcludedAttempts']);
        $this->assertSame(3, $snapshot['captchaExcludedDenominator']);
        $this->assertSame(0.3333, $snapshot['captchaExcludedThankYouRate']);
        $this->assertFalse($snapshot['meetsCaptchaExcludedGoal50']);
        $this->assertSame(0.25, $snapshot['challengeOnEligibleRate']);
        $this->assertSame([
            ['code' => 'captcha', 'count' => 1],
            ['code' => 'missing_info', 'count' => 1],
        ], $snapshot['topStopReasons']);
        $this->assertArrayHasKey('byAts', $snapshot);
        $this->assertArrayHasKey('softgardenSlice', $snapshot);
        $this->assertArrayHasKey('plan43Signals', $snapshot);
        $this->assertArrayHasKey('staffResidual', $snapshot);
        $this->assertSame(0, $snapshot['softgardenSlice']['eligibleAttempts']);
        $this->assertNull($snapshot['softgardenSlice']['meetsStretchTarget']);
        $this->assertSame(1, $snapshot['staffResidual']['residualChallengeCount']);
        $this->assertSame(0.25, $snapshot['staffResidual']['residualChallengeRate']);
        $this->assertSame(1, $snapshot['staffResidual']['residualKinds']['captcha']);
        $this->assertSame(0, $snapshot['staffResidual']['nonResidualChallengeCount']);
        $this->assertArrayHasKey('takeoverOutcomes', $snapshot['staffResidual']);
        $this->assertArrayHasKey('deadOnOpenRate', $snapshot['staffResidual']['takeoverOutcomes']);
        $this->assertArrayHasKey('resumedAiCount', $snapshot['staffResidual']['takeoverOutcomes']);
    }

    public function test_captcha_solver_stops_are_excluded_from_goal_denominator(): void
    {
        ApplyAttempt::factory()->success('ok-1')->create([
            'created_at' => now()->subDay(),
            'form_plan' => ['confirmation' => ['detected' => true]],
        ]);
        ApplyAttempt::factory()->retryable('captcha_solver_not_configured')->create([
            'created_at' => now()->subDay(),
            'form_plan' => ['steps' => [['step' => 1]], 'block' => ['kind' => 'captcha']],
        ]);
        ApplyAttempt::factory()->retryable('stuck_next_no_progress')->create([
            'created_at' => now()->subDay(),
            'form_plan' => ['steps' => [['step' => 1, 'action' => 'stuck_next']]],
        ]);

        $snapshot = (new ModeBThankYouKpi)->snapshot(7);

        $this->assertSame(3, $snapshot['eligibleAttempts']);
        $this->assertSame(1, $snapshot['thankYouSuccesses']);
        $this->assertSame(1, $snapshot['captchaExcludedAttempts']);
        $this->assertSame(2, $snapshot['captchaExcludedDenominator']);
        $this->assertSame(0.5, $snapshot['captchaExcludedThankYouRate']);
        $this->assertTrue($snapshot['meetsCaptchaExcludedGoal50']);
    }

    public function test_snapshot_breaks_down_by_ats_and_softgarden_slice(): void
    {
        $softListing = Listing::factory()->create([
            'apply_url' => 'https://acme.softgarden.io/job/1/apply',
        ]);
        $personioListing = Listing::factory()->create([
            'apply_url' => 'https://acme.jobs.personio.de/job/9',
        ]);
        $swissListing = Listing::factory()->create([
            'apply_url' => 'https://karriere.swisslife-select.de/apply/1',
        ]);

        $softApp = Application::factory()->applying()->for($softListing)->create();
        $personioApp = Application::factory()->applying()->for($personioListing)->create();
        $swissApp = Application::factory()->applying()->for($swissListing)->create();

        ApplyAttempt::factory()->success('sg-ok')->create([
            'application_id' => $softApp->id,
            'created_at' => now()->subDay(),
            'form_plan' => [
                'confirmation' => ['detected' => true],
                'submit_clicked' => true,
                'captcha_resolve' => ['resolved' => true],
            ],
        ]);
        ApplyAttempt::factory()->retryable('softgarden_cv_not_ready')->create([
            'application_id' => $softApp->id,
            'created_at' => now()->subDay(),
            'form_plan' => [
                'steps' => [['step' => 1, 'action' => 'fill']],
                'resume' => ['mode' => 'mid_flow', 'enabled' => true],
            ],
        ]);
        ApplyAttempt::factory()->success('personio-ok')->create([
            'application_id' => $personioApp->id,
            'created_at' => now()->subDay(),
            'form_plan' => ['confirmation' => ['detected' => true], 'ats_hint' => 'personio'],
        ]);
        ApplyAttempt::factory()->retryable('confirmation_not_found')->create([
            'application_id' => $swissApp->id,
            'created_at' => now()->subDay(),
            'form_plan' => [
                'steps' => [['step' => 2, 'action' => 'final_submit']],
                'submit_clicked' => true,
                'resume' => ['mode' => 'confirm_only', 'enabled' => true],
            ],
        ]);

        $snapshot = (new ModeBThankYouKpi)->snapshot(7);

        $this->assertSame(4, $snapshot['eligibleAttempts']);
        $this->assertSame(2, $snapshot['thankYouSuccesses']);
        $this->assertSame(0.5, $snapshot['eligibleThankYouRate']);

        $byAts = collect($snapshot['byAts'])->keyBy('ats');
        $this->assertSame(2, $byAts['softgarden']['eligibleAttempts']);
        $this->assertSame(1, $byAts['softgarden']['thankYouSuccesses']);
        $this->assertSame(1, $byAts['personio']['eligibleAttempts']);
        $this->assertSame(1, $byAts['swisslife']['eligibleAttempts']);
        $this->assertSame(0, $byAts['swisslife']['thankYouSuccesses']);

        $this->assertSame(3, $snapshot['softgardenSlice']['eligibleAttempts']);
        $this->assertSame(1, $snapshot['softgardenSlice']['thankYouSuccesses']);
        $this->assertSame(0.3333, $snapshot['softgardenSlice']['eligibleThankYouRate']);
        $this->assertFalse($snapshot['softgardenSlice']['meetsStretchTarget']);

        $this->assertSame(2, $snapshot['plan43Signals']['submitClicked']);
        $this->assertSame(1, $snapshot['plan43Signals']['captchaResolveResolved']);
        $this->assertSame(1, $snapshot['plan43Signals']['resumeMidFlow']);
        $this->assertSame(1, $snapshot['plan43Signals']['resumeConfirmOnly']);
        $this->assertSame(1, $snapshot['plan43Signals']['softgardenCvNotReady']);
        $this->assertSame(1, $snapshot['plan43Signals']['confirmationNotFound']);
        $this->assertSame(0, $snapshot['plan43Signals']['formStillOpen']);
        $this->assertSame(0, $snapshot['plan43Signals']['confirmationAmbiguous']);
    }

    public function test_is_eligible_requires_form_evidence_for_non_success_attempts(): void
    {
        $kpi = new ModeBThankYouKpi;

        $this->assertFalse($kpi->isEligible(new ApplyAttempt([
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'worker_timeout',
            'form_plan' => null,
        ])));

        $this->assertTrue($kpi->isEligible(new ApplyAttempt([
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'worker_timeout',
            'form_plan' => ['steps' => [['index' => 1]]],
        ])));

        $this->assertTrue($kpi->isEligible(new ApplyAttempt([
            'kind' => ApplyAttemptKind::Retryable,
            'stop_reason' => 'stuck_next_no_progress',
            'form_plan' => [
                'resume' => [
                    'enabled' => true,
                    'mode' => 'mid_flow',
                    'seeded_answers' => 2,
                ],
            ],
        ])));
    }

    public function test_is_ineligible_stop_reason_handles_prefixed_codes(): void
    {
        $kpi = new ModeBThankYouKpi;

        $this->assertTrue($kpi->isIneligibleStopReason('external_apply:https://board.example.test'));
        $this->assertTrue($kpi->isIneligibleStopReason('missing_company_apply_url'));
        $this->assertFalse($kpi->isIneligibleStopReason('missing_info:telefon'));
    }

    public function test_resolve_ats_prefers_form_plan_hint_then_listing_url(): void
    {
        $kpi = new ModeBThankYouKpi;
        $listing = Listing::factory()->create([
            'apply_url' => 'https://acme.softgarden.io/job/1',
        ]);
        $application = Application::factory()->applying()->for($listing)->create();
        $attempt = ApplyAttempt::factory()->retryable('stuck_next')->create([
            'application_id' => $application->id,
            'form_plan' => [
                'steps' => [['step' => 1]],
                'ats_hint' => 'personio',
            ],
        ]);
        $attempt->load('application.listing');

        $this->assertSame(AtsHintFromUrl::BUCKET_PERSONIO, $kpi->resolveAts($attempt));
    }
}
