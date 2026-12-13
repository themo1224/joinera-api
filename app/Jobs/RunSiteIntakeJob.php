<?php

namespace App\Jobs;

use App\Models\IntakeRun;
use App\Services\RunSiteIntake;
use App\Services\StartIntakeRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RunSiteIntakeJob implements ShouldQueue
{
    use Queueable;

    /**
     * Deeper lookback crawls (many keywords × pages × details) need a long timeout.
     * Keep above DB queue retry_after floor.
     */
    public int $timeout = 3600;

    public function __construct(
        public readonly int $intakeRunId,
        public readonly string $site,
    ) {
    }

    public function handle(RunSiteIntake $runSiteIntake, StartIntakeRun $startIntakeRun): void
    {
        $run = IntakeRun::query()->find($this->intakeRunId);

        if ($run === null) {
            return;
        }

        if ($run->lookback_days !== null && $run->lookback_days > 0) {
            config(['joinera.sites.intake_lookback_days' => (int) $run->lookback_days]);
        }

        $runSiteIntake->handle($run, $this->site);
        $startIntakeRun->markFinishedIfComplete($run->fresh());
    }
}
