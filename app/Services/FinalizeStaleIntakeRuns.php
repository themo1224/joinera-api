<?php

namespace App\Services;

use App\Enums\IntakeRunSiteStatus;
use App\Models\BoardScrapeState;
use App\Models\IntakeRun;
use App\Models\IntakeRunSite;
use Illuminate\Support\Carbon;

class FinalizeStaleIntakeRuns
{
    public const DEFAULT_STALE_SECONDS = 7200;

    public function __construct(
        private readonly StartIntakeRun $startIntakeRun,
    ) {}

    /**
     * Close unfinished intake runs that have been open longer than the stale window
     * (missing site jobs never wrote a row). Also backfill board_scrape_states when
     * a fully-ok finished run exists but last_success_at was never recorded.
     *
     * @return list<int> finalized run ids
     */
    public function handle(?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $staleBefore = $now->copy()->subSeconds($this->staleSeconds());
        $finalized = [];

        $staleRuns = IntakeRun::query()
            ->whereNull('finished_at')
            ->where('started_at', '<=', $staleBefore)
            ->orderBy('id')
            ->get();

        foreach ($staleRuns as $run) {
            $this->abandonMissingSites($run);
            $this->startIntakeRun->markFinishedIfComplete($run->fresh() ?? $run);
            $run->refresh();
            if ($run->finished_at !== null) {
                $finalized[] = (int) $run->id;
            }
        }

        $this->backfillLastSuccessFromHistory();

        return $finalized;
    }

    private function abandonMissingSites(IntakeRun $run): void
    {
        $expected = $this->startIntakeRun->expectedSites($run);
        if ($expected === []) {
            if ($run->finished_at === null) {
                $run->finished_at = Carbon::now();
                $run->save();
            }

            return;
        }

        $existing = $run->sites()
            ->pluck('site')
            ->filter(fn (mixed $site): bool => is_string($site) && $site !== '')
            ->all();

        foreach ($expected as $site) {
            if (in_array($site, $existing, true)) {
                continue;
            }

            IntakeRunSite::query()->create([
                'intake_run_id' => $run->id,
                'site' => $site,
                'status' => IntakeRunSiteStatus::Failed,
                'error' => 'stale_abandoned: site job did not finish before scrape stale window',
                'listings_created' => 0,
            ]);
        }
    }

    private function backfillLastSuccessFromHistory(): void
    {
        $state = BoardScrapeState::current();
        if ($state->last_success_at !== null) {
            return;
        }

        $runs = IntakeRun::query()
            ->whereNotNull('finished_at')
            ->orderByDesc('finished_at')
            ->limit(25)
            ->get();

        foreach ($runs as $run) {
            $expected = $this->startIntakeRun->expectedSites($run);
            if ($expected === []) {
                continue;
            }

            $okCount = $run->sites()
                ->where('status', IntakeRunSiteStatus::Ok)
                ->count();

            if ($okCount < count($expected)) {
                continue;
            }

            $state->markSuccessful($run->finished_at);

            return;
        }
    }

    private function staleSeconds(): int
    {
        return max(300, (int) config(
            'joinera.sites.intake_stale_seconds',
            self::DEFAULT_STALE_SECONDS,
        ));
    }
}
