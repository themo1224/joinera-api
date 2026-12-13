<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\ApplyAttemptKind;
use App\Jobs\RecordApplyChallengeAlert;
use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Models\BlockEvent;
use App\Services\Apply\ApplyRetryCircuitBreaker;
use App\Services\Apply\ReclaimStaleApplyAttempts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ReclaimStaleApplyAttemptsTest extends TestCase
{
    use RefreshDatabase;

    public function test_reclaim_finalizes_stale_open_attempts_idempotently(): void
    {
        // Keep escalation from pausing the app that still has a fresh open attempt.
        config(['joinera.apply.stale_applying_seconds' => 3600]);

        $application = Application::factory()->applying()->create();

        $stale = ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => null,
            'stop_reason' => null,
        ]);
        ApplyAttempt::query()->whereKey($stale->id)->update([
            'updated_at' => now()->subMinutes(30),
            'created_at' => now()->subMinutes(30),
        ]);

        $fresh = ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => null,
            'stop_reason' => null,
        ]);

        $result = app(ReclaimStaleApplyAttempts::class)->handle();

        $this->assertSame(1, $result['reclaimed']);
        $this->assertSame([$stale->id], $result['attemptIds']);
        $this->assertSame(0, $result['escalated']);

        $stale->refresh();
        $this->assertSame(ApplyAttemptKind::Retryable, $stale->kind);
        $this->assertSame(ReclaimStaleApplyAttempts::STOP_REASON, $stale->stop_reason);

        $fresh->refresh();
        $this->assertNull($fresh->kind);

        $this->assertSame(ApplicationStatus::Applying, $application->fresh()->status);

        $second = app(ReclaimStaleApplyAttempts::class)->handle();
        $this->assertSame(0, $second['reclaimed']);
        $this->assertSame(0, $second['escalated']);
    }

    public function test_artisan_command_reclaims_stale_attempts(): void
    {
        Queue::fake([RecordApplyChallengeAlert::class]);

        $application = Application::factory()->applying()->create();
        $stale = ApplyAttempt::factory()->create([
            'application_id' => $application->id,
            'kind' => null,
        ]);
        ApplyAttempt::query()->whereKey($stale->id)->update([
            'updated_at' => now()->subSeconds(ReclaimStaleApplyAttempts::STALE_AFTER_SECONDS + 60),
        ]);

        $exit = Artisan::call('apply:reclaim-stale-attempts');

        $this->assertSame(0, $exit);
        $this->assertSame(ApplyAttemptKind::Challenge, $stale->fresh()->kind);
        $this->assertSame(ApplyRetryCircuitBreaker::STOP_REASON_STALE_APPLYING, $stale->fresh()->stop_reason);
        $this->assertSame(ApplicationStatus::Paused, $application->fresh()->status);
    }

    public function test_reclaim_escalates_stuck_applying_with_no_progress(): void
    {
        Queue::fake([RecordApplyChallengeAlert::class]);
        config([
            'joinera.apply.stale_applying_seconds' => 1800,
            'joinera.apply.same_stop_reason_limit' => 3,
        ]);

        $application = Application::factory()->applying()->create();
        $attempt = ApplyAttempt::factory()->retryable('form_still_open')->create([
            'application_id' => $application->id,
        ]);
        ApplyAttempt::query()->whereKey($attempt->id)->update([
            'updated_at' => now()->subSeconds(1900),
        ]);

        $result = app(ReclaimStaleApplyAttempts::class)->handle();

        $this->assertSame(0, $result['reclaimed']);
        $this->assertSame(1, $result['escalated']);
        $this->assertSame([$application->id], $result['escalatedApplicationIds']);

        $attempt->refresh();
        $this->assertSame(ApplyAttemptKind::Challenge, $attempt->kind);
        $this->assertSame(ApplyRetryCircuitBreaker::STOP_REASON_STALE_APPLYING, $attempt->stop_reason);
        $this->assertSame(ApplicationStatus::Paused, $application->fresh()->status);
        $this->assertSame(
            1,
            BlockEvent::query()
                ->where('application_id', $application->id)
                ->where('observed_kind', ApplyRetryCircuitBreaker::STOP_REASON_STALE_APPLYING)
                ->whereNull('resolved_at')
                ->count(),
        );
    }

    public function test_reclaim_trips_circuit_on_consecutive_same_reason(): void
    {
        Queue::fake([RecordApplyChallengeAlert::class]);
        config([
            'joinera.apply.stale_applying_seconds' => 1800,
            'joinera.apply.same_stop_reason_limit' => 3,
        ]);

        $application = Application::factory()->applying()->create();
        ApplyAttempt::factory()->retryable('worker_timeout')->create([
            'application_id' => $application->id,
        ]);
        ApplyAttempt::factory()->retryable('worker_timeout')->create([
            'application_id' => $application->id,
        ]);
        $latest = ApplyAttempt::factory()->retryable('worker_timeout')->create([
            'application_id' => $application->id,
        ]);
        ApplyAttempt::query()->whereKey($latest->id)->update([
            'updated_at' => now()->subSeconds(1900),
        ]);

        $result = app(ReclaimStaleApplyAttempts::class)->handle();

        $this->assertSame(1, $result['escalated']);
        $latest->refresh();
        $this->assertSame(ApplyAttemptKind::Challenge, $latest->kind);
        $this->assertSame('worker_timeout', $latest->stop_reason);
        $this->assertSame(ApplicationStatus::Paused, $application->fresh()->status);
    }
}
