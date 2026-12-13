<?php

namespace App\Services;

use App\Models\BoardScrapeState;
use App\Models\IntakeRun;
use Illuminate\Support\Carbon;

class StartManualBoardScrape
{
    public const DEFAULT_LOOKBACK_DAYS = 21;

    public const MAX_LOOKBACK_DAYS = 60;

    /** @var list<string> */
    public const Q12_SITES = ['azubiyo', 'ausbildung.de', 'arbeitsagentur.de'];

    public function __construct(
        private readonly StartIntakeRun $startIntakeRun,
        private readonly FinalizeStaleIntakeRuns $finalizeStaleIntakeRuns,
    ) {}

    /**
     * @return array{ok: true, run: IntakeRun, lookbackDays: int, sites: list<string>}
     *         |array{ok: false, code: 'scrape_already_running', run: IntakeRun}
     */
    public function handle(): array
    {
        $this->finalizeStaleIntakeRuns->handle();

        $running = IntakeRun::query()
            ->whereNull('finished_at')
            ->orderByDesc('id')
            ->first();

        if ($running !== null) {
            return [
                'ok' => false,
                'code' => 'scrape_already_running',
                'run' => $running,
            ];
        }

        $lookbackDays = $this->lookbackDaysFromLastSuccess();
        $result = $this->startIntakeRun->handle(
            self::Q12_SITES,
            $lookbackDays,
            'manual',
        );

        return [
            'ok' => true,
            'run' => $result['run'],
            'lookbackDays' => $lookbackDays,
            'sites' => $result['sites'],
        ];
    }

    public function lookbackDaysFromLastSuccess(?Carbon $now = null): int
    {
        $now ??= Carbon::now();
        $lastSuccess = BoardScrapeState::current()->last_success_at;

        if ($lastSuccess === null) {
            return self::DEFAULT_LOOKBACK_DAYS;
        }

        $days = (int) $lastSuccess->diffInDays($now);

        return max(1, min(self::MAX_LOOKBACK_DAYS, $days + 1));
    }

    /**
     * @return array{
     *     lastSuccessAt: string|null,
     *     running: bool,
     *     runId: int|null,
     *     lookbackDays: int,
     *     startedAt: string|null
     * }
     */
    public function status(): array
    {
        $this->finalizeStaleIntakeRuns->handle();

        $state = BoardScrapeState::current()->fresh() ?? BoardScrapeState::current();
        $running = IntakeRun::query()
            ->whereNull('finished_at')
            ->orderByDesc('id')
            ->first();

        return [
            'lastSuccessAt' => $state->last_success_at?->toISOString(),
            'running' => $running !== null,
            'runId' => $running?->id,
            'lookbackDays' => $this->lookbackDaysFromLastSuccess(),
            'startedAt' => $running?->started_at?->toISOString(),
        ];
    }
}
