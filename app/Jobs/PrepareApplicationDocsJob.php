<?php

namespace App\Jobs;

use App\Enums\ApplicationStatus;
use App\Exceptions\LlmRequestException;
use App\Models\Application;
use App\Services\Apply\ApplyInFlightGate;
use App\Services\Docs\PrepareApplicationDocuments;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Must wait for DB commit: queue-selected runs inside a transaction and the
 * worker can otherwise load a missing application and no-op (stuck Queued).
 */
class PrepareApplicationDocsJob implements ShouldBeUnique, ShouldQueue, ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120, 300];

    public function __construct(
        public readonly int $applicationId,
        public readonly bool $force = false,
    ) {
        $this->onQueue((string) config('joinera.queues.docs', 'docs'));
    }

    public function uniqueId(): string
    {
        return (string) $this->applicationId.($this->force ? ':force' : '');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('docs-prepare-'.$this->applicationId))->releaseAfter(60),
        ];
    }

    public function handle(PrepareApplicationDocuments $prepare, ApplyInFlightGate $gate): void
    {
        // Serial gate: only one docs→apply pipeline may start while another is in-flight.
        // force=true Staff regenerate may still run for the holder / paused apps inside prepare.
        if (! $this->force) {
            $application = Application::query()->find($this->applicationId);
            if (
                $application !== null
                && $application->status === ApplicationStatus::Queued
                && Application::query()
                    ->where('status', ApplicationStatus::Queued)
                    ->where('id', '<', $application->id)
                    ->exists()
            ) {
                // FIFO: older queued apps go first (advance-serial-queue also prefers lowest id).
                $this->release($gate->deferSeconds());

                return;
            }

            if (! $gate->tryAcquire($this->applicationId)) {
                $this->release($gate->deferSeconds());

                return;
            }
        }

        try {
            $prepare->handle($this->applicationId, $this->force);
        } catch (LlmRequestException $exception) {
            throw $exception;
        }
    }
}
