<?php

namespace Tests\Unit;

use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Services\Apply\ApplyRetryCircuitBreaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApplyRetryCircuitBreakerTest extends TestCase
{
    use RefreshDatabase;

    public function test_normalize_stop_reason_strips_suffix_and_empty(): void
    {
        $breaker = app(ApplyRetryCircuitBreaker::class);

        $this->assertSame('form_still_open', $breaker->normalizeStopReason('form_still_open:extra'));
        $this->assertSame('worker_timeout', $breaker->normalizeStopReason(' Worker_Timeout '));
        $this->assertSame('unknown', $breaker->normalizeStopReason(null));
        $this->assertSame('unknown', $breaker->normalizeStopReason(''));
    }

    public function test_consecutive_count_stops_on_different_reason_or_kind(): void
    {
        config(['joinera.apply.same_stop_reason_limit' => 3]);
        $breaker = app(ApplyRetryCircuitBreaker::class);
        $application = Application::factory()->applying()->create();

        ApplyAttempt::factory()->retryable('form_still_open')->create([
            'application_id' => $application->id,
        ]);
        ApplyAttempt::factory()->retryable('worker_timeout')->create([
            'application_id' => $application->id,
        ]);
        ApplyAttempt::factory()->retryable('form_still_open')->create([
            'application_id' => $application->id,
        ]);
        ApplyAttempt::factory()->retryable('form_still_open')->create([
            'application_id' => $application->id,
        ]);

        $this->assertSame(2, $breaker->consecutiveSameRetryableCount((int) $application->id, 'form_still_open'));
        // 2 prior + current → trip; 2 already counted (includeCurrent) → under limit.
        $this->assertTrue($breaker->shouldTrip((int) $application->id, 'form_still_open', includeCurrent: false));
        $this->assertFalse($breaker->shouldTrip((int) $application->id, 'form_still_open', includeCurrent: true));
    }

    public function test_should_trip_when_prior_plus_current_reaches_limit(): void
    {
        config(['joinera.apply.same_stop_reason_limit' => 3]);
        $breaker = app(ApplyRetryCircuitBreaker::class);
        $application = Application::factory()->applying()->create();

        ApplyAttempt::factory()->retryable('form_still_open')->create([
            'application_id' => $application->id,
        ]);
        ApplyAttempt::factory()->retryable('form_still_open')->create([
            'application_id' => $application->id,
        ]);

        $this->assertTrue($breaker->shouldTrip((int) $application->id, 'form_still_open', includeCurrent: false));
    }

    public function test_scene_handoff_codes_trip_after_two_retries(): void
    {
        config([
            'joinera.apply.same_stop_reason_limit' => 3,
            'joinera.apply.scene_handoff_stop_reason_limit' => 2,
        ]);
        $breaker = app(ApplyRetryCircuitBreaker::class);
        $application = Application::factory()->applying()->create();

        ApplyAttempt::factory()->retryable('entry_cta_miss')->create([
            'application_id' => $application->id,
        ]);

        $this->assertTrue($breaker->isSceneHandoffStopReason('entry_cta_miss'));
        $this->assertSame(2, $breaker->limitForStopReason('entry_cta_miss'));
        $this->assertSame(3, $breaker->limitForStopReason('step_nav_not_found'));
        // 1 prior + current → trip at limit 2
        $this->assertTrue($breaker->shouldTrip((int) $application->id, 'entry_cta_miss', includeCurrent: false));
        // Generic nav miss still needs 3
        $this->assertFalse($breaker->shouldTrip((int) $application->id, 'step_nav_not_found', includeCurrent: false));
    }
}
