<?php

namespace App\Services\Apply;

use App\Enums\ApplicationStatus;
use App\Events\ApplicationStatusChanged;
use App\Jobs\PrepareApplicationDocsJob;
use App\Jobs\SubmitApplicationJob;
use App\Models\Application;
use App\Services\AssertApplicationDocsReadyForModeB;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * When the global in-flight slot is free, start exactly one queued Application
 * (docs prepare, or markApplying + SubmitApplicationJob when docs already ready).
 */
class AdvanceSerialApplyQueue
{
    public function __construct(
        private readonly ApplyInFlightGate $gate = new ApplyInFlightGate,
        private readonly AssertApplicationDocsReadyForModeB $docsReady = new AssertApplicationDocsReadyForModeB,
    ) {}

    /**
     * @return array{advanced: bool, application_id: int|null, action: string|null}
     */
    public function handle(): array
    {
        return $this->gate->withGateLock(function (): array {
            if ($this->gate->countInFlight() >= $this->gate->maxInFlight()) {
                return ['advanced' => false, 'application_id' => null, 'action' => null];
            }

            /** @var Application|null $application */
            $application = Application::query()
                ->where('status', ApplicationStatus::Queued)
                ->orderBy('id')
                ->first();

            if ($application === null) {
                return ['advanced' => false, 'application_id' => null, 'action' => null];
            }

            $docs = $this->docsReady->handle($application);
            if ($docs['ready']) {
                $this->promoteQueued($application, ApplicationStatus::Applying);
                SubmitApplicationJob::dispatch($application->id);

                Log::info('apply.serial_advance_submit', [
                    'application_id' => $application->id,
                ]);

                return [
                    'advanced' => true,
                    'application_id' => (int) $application->id,
                    'action' => 'submit',
                ];
            }

            // Reserve the global slot immediately so a concurrent advance cannot start a second pipeline.
            $this->promoteQueued($application, ApplicationStatus::PreparingDocs);
            PrepareApplicationDocsJob::dispatch($application->id);

            Log::info('apply.serial_advance_docs', [
                'application_id' => $application->id,
            ]);

            return [
                'advanced' => true,
                'application_id' => (int) $application->id,
                'action' => 'docs',
            ];
        });
    }

    private function promoteQueued(Application $application, ApplicationStatus $to): void
    {
        DB::transaction(function () use ($application, $to): void {
            /** @var Application $locked */
            $locked = Application::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ApplicationStatus::Queued) {
                return;
            }

            $from = $locked->status->value;
            $locked->status = $to;
            $locked->docs_failure_code = null;
            $locked->save();

            ApplicationStatusChanged::dispatch(
                $locked->id,
                $from,
                $to->value,
            );

            $application->refresh();
        });
    }
}
