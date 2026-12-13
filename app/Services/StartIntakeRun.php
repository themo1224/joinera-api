<?php

namespace App\Services;

use App\Enums\IntakeRunSiteStatus;
use App\Jobs\RunSiteIntakeJob;
use App\Models\BoardScrapeState;
use App\Models\IntakeRun;
use Illuminate\Support\Carbon;

class StartIntakeRun
{
    /**
     * @param  list<string>|null  $sites
     * @return array{run: IntakeRun, sites: list<string>}
     */
    public function handle(
        ?array $sites = null,
        ?int $lookbackDays = null,
        string $trigger = 'system',
    ): array {
        $resolvedSites = $sites ?? $this->configuredSites();

        $run = IntakeRun::query()->create([
            'started_at' => Carbon::now(),
            'finished_at' => null,
            'trigger' => $trigger,
            'lookback_days' => $lookbackDays,
            'expected_sites' => $resolvedSites,
        ]);

        if ($resolvedSites === []) {
            $run->finished_at = Carbon::now();
            $run->save();

            return ['run' => $run, 'sites' => []];
        }

        $queue = (string) config('joinera.queues.intake', 'intake');

        foreach ($resolvedSites as $site) {
            RunSiteIntakeJob::dispatch($run->id, $site)->onQueue($queue);
        }

        return ['run' => $run, 'sites' => $resolvedSites];
    }

    public function markFinishedIfComplete(IntakeRun $run): void
    {
        $expected = $this->expectedSites($run);

        if ($expected === []) {
            return;
        }

        if ($run->sites()->count() < count($expected)) {
            return;
        }

        if ($run->finished_at !== null) {
            return;
        }

        $run->finished_at = Carbon::now();
        $run->save();

        $this->maybeRecordSuccessfulScrape($run->fresh() ?? $run);
    }

    /**
     * @return list<string>
     */
    public function expectedSites(IntakeRun $run): array
    {
        $stored = $run->expected_sites;

        if (is_array($stored) && $stored !== []) {
            return array_values(array_filter(
                $stored,
                fn (mixed $site): bool => is_string($site) && $site !== '',
            ));
        }

        return $this->configuredSites();
    }

    private function maybeRecordSuccessfulScrape(IntakeRun $run): void
    {
        if ($run->finished_at === null) {
            return;
        }

        $expected = $this->expectedSites($run);

        if ($expected === []) {
            return;
        }

        $okCount = $run->sites()
            ->where('status', IntakeRunSiteStatus::Ok)
            ->count();

        if ($okCount < count($expected)) {
            return;
        }

        BoardScrapeState::current()->markSuccessful($run->finished_at);
    }

    /**
     * @return list<string>
     */
    private function configuredSites(): array
    {
        $sites = config('joinera.sites.v1', []);

        if (! is_array($sites)) {
            return [];
        }

        return array_values(array_filter(
            $sites,
            fn (mixed $site): bool => is_string($site) && $site !== '',
        ));
    }
}
