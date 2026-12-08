<?php

namespace App\Console\Commands;

use App\Support\ModeBThankYouKpi;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Plan 44 — weekly live thank-you proof report (JSON + optional markdown artifact).
 */
class LiveProofReportCommand extends Command
{
    protected $signature = 'joinera:live-proof-report
                            {--days=7 : Rolling window in days}
                            {--write : Write markdown under storage/app/live-proof/}';

    protected $description = 'Plan 44 — publish Mode B live thank-you % by ATS (and Softgarden slice)';

    public function handle(ModeBThankYouKpi $kpi): int
    {
        $days = max(1, (int) $this->option('days'));
        $snapshot = $kpi->snapshot($days);
        $cohort = $this->readCohort();
        $targetWeeklyN = 25;
        $softgardenWeeklyTarget = 8;

        $payload = [
            'plan' => 44,
            'generatedAt' => now()->toIso8601String(),
            'targetWeeklyN' => $targetWeeklyN,
            'softgardenWeeklyTarget' => $softgardenWeeklyTarget,
            'weekVolume' => $this->weekVolume($snapshot, $targetWeeklyN, $softgardenWeeklyTarget),
            'cohort' => $cohort,
            'liveThankYou' => $snapshot,
        ];

        $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        if ($this->option('write')) {
            $isoWeek = now()->format('o-\WW');
            $dir = storage_path('app/live-proof');
            File::ensureDirectoryExists($dir);
            $path = $dir.DIRECTORY_SEPARATOR.$isoWeek.'.md';
            File::put($path, $this->toMarkdown($payload));
            $this->info('Wrote '.$path);
        }

        return self::SUCCESS;
    }

    /**
     * Informational PASS/MISS for Week 1 volume + rate signals (exit code stays SUCCESS).
     *
     * @param  array<string, mixed>  $snapshot
     * @return array{
     *     eligibleAttempts: int,
     *     softgardenEligibleAttempts: int,
     *     meetsWeeklyEligibleN: bool,
     *     meetsSoftgardenWeeklyN: bool,
     *     primaryRateMeets70: bool|null,
     *     softgardenStretchMeets80: bool|null,
     *     volumePass: bool
     * }
     */
    private function weekVolume(array $snapshot, int $targetWeeklyN, int $softgardenWeeklyTarget): array
    {
        $eligible = (int) ($snapshot['eligibleAttempts'] ?? 0);
        /** @var array<string, mixed> $slice */
        $slice = is_array($snapshot['softgardenSlice'] ?? null) ? $snapshot['softgardenSlice'] : [];
        $softgardenEligible = (int) ($slice['eligibleAttempts'] ?? 0);
        $meetsN = $eligible >= $targetWeeklyN;
        $meetsSg = $softgardenEligible >= $softgardenWeeklyTarget;

        $primaryRate = $snapshot['eligibleThankYouRate'] ?? null;
        $primaryRateMeets70 = is_numeric($primaryRate) ? ((float) $primaryRate) >= 0.7 : null;

        $stretch = $slice['meetsStretchTarget'] ?? null;
        $softgardenStretchMeets80 = is_bool($stretch) ? $stretch : null;

        return [
            'eligibleAttempts' => $eligible,
            'softgardenEligibleAttempts' => $softgardenEligible,
            'meetsWeeklyEligibleN' => $meetsN,
            'meetsSoftgardenWeeklyN' => $meetsSg,
            'primaryRateMeets70' => $primaryRateMeets70,
            'softgardenStretchMeets80' => $softgardenStretchMeets80,
            'volumePass' => $meetsN && $meetsSg,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readCohort(): ?array
    {
        $path = storage_path('app/live-proof/cohort.json');
        if (! is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (! is_array($decoded)) {
            return null;
        }

        return [
            'week' => $decoded['week'] ?? null,
            'target_n' => $decoded['target_n'] ?? null,
            'softgarden_target' => $decoded['softgarden_target'] ?? null,
            'listing_ids' => array_values(array_filter((array) ($decoded['listing_ids'] ?? []), 'is_numeric')),
            'application_ids' => array_values(array_filter((array) ($decoded['application_ids'] ?? []), 'is_numeric')),
            'notes' => isset($decoded['notes']) && is_string($decoded['notes']) ? $decoded['notes'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function toMarkdown(array $payload): string
    {
        /** @var array<string, mixed> $live */
        $live = is_array($payload['liveThankYou'] ?? null) ? $payload['liveThankYou'] : [];
        $rate = $live['eligibleThankYouRate'] ?? null;
        $ratePct = is_numeric($rate) ? round(((float) $rate) * 100, 1).'%' : 'n/a';
        $captchaExRate = $live['captchaExcludedThankYouRate'] ?? null;
        $captchaExPct = is_numeric($captchaExRate) ? round(((float) $captchaExRate) * 100, 1).'%' : 'n/a';
        $captchaExN = (int) ($live['captchaExcludedAttempts'] ?? 0);
        $captchaExDenom = (int) ($live['captchaExcludedDenominator'] ?? 0);
        $captchaGoal = $live['meetsCaptchaExcludedGoal50'] ?? null;
        $captchaGoalLine = $captchaGoal === true
            ? 'PASS captcha-excluded ≥50%'
            : ($captchaGoal === false ? 'MISS captcha-excluded ≥50%' : 'captcha-excluded goal: n/a');

        /** @var array<string, mixed> $slice */
        $slice = is_array($live['softgardenSlice'] ?? null) ? $live['softgardenSlice'] : [];
        $sliceRate = $slice['eligibleThankYouRate'] ?? null;
        $slicePct = is_numeric($sliceRate) ? round(((float) $sliceRate) * 100, 1).'%' : 'n/a';
        $meets = $slice['meetsStretchTarget'] ?? null;
        $stretchLine = $meets === true
            ? 'PASS Softgarden stretch (≥80%)'
            : ($meets === false ? 'MISS Softgarden stretch (≥80%)' : 'Softgarden stretch: n/a (no eligible Softgarden attempts)');

        /** @var array<string, mixed> $volume */
        $volume = is_array($payload['weekVolume'] ?? null) ? $payload['weekVolume'] : [];
        $meetsN = ($volume['meetsWeeklyEligibleN'] ?? false) === true;
        $meetsSg = ($volume['meetsSoftgardenWeeklyN'] ?? false) === true;
        $volumePass = ($volume['volumePass'] ?? false) === true;
        $primary70 = $volume['primaryRateMeets70'] ?? null;
        $primary70Line = $primary70 === true
            ? 'PASS primary ≥70%'
            : ($primary70 === false ? 'MISS primary ≥70%' : 'primary ≥70%: n/a');

        $lines = [
            '# Live proof report (Plan 44)',
            '',
            '- Generated: '.($payload['generatedAt'] ?? ''),
            '- Window days: '.($live['windowDays'] ?? ''),
            '- Target weekly N: '.($payload['targetWeeklyN'] ?? 25).' eligible (Softgarden curated ≥'.($payload['softgardenWeeklyTarget'] ?? 8).')',
            '- Week volume: **'.($volumePass ? 'PASS' : 'MISS').'** (eligible N '.($meetsN ? 'PASS' : 'MISS').' '.$volume['eligibleAttempts'].'/'.($payload['targetWeeklyN'] ?? 25).'; Softgarden N '.($meetsSg ? 'PASS' : 'MISS').' '.$volume['softgardenEligibleAttempts'].'/'.($payload['softgardenWeeklyTarget'] ?? 8).')',
            '- Eligible thank-you rate: **'.$ratePct.'** ('.$live['thankYouSuccesses'].'/'.$live['eligibleAttempts'].') — '.$primary70Line.' (informational until volume PASS)',
            '- Captcha-excluded thank-you rate: **'.$captchaExPct.'** ('.$live['thankYouSuccesses'].'/'.$captchaExDenom.'; captcha excluded '.$captchaExN.') — '.$captchaGoalLine,
            '- Softgarden slice: **'.$slicePct.'** ('.$slice['thankYouSuccesses'].'/'.$slice['eligibleAttempts'].') — '.$stretchLine,
            '',
            '## By ATS',
            '',
        ];

        /** @var list<array<string, mixed>> $byAts */
        $byAts = is_array($live['byAts'] ?? null) ? $live['byAts'] : [];
        if ($byAts === []) {
            $lines[] = '_No eligible attempts in window._';
        } else {
            $lines[] = '| ATS | Eligible | Thank-you | Rate |';
            $lines[] = '|-----|----------|-----------|------|';
            foreach ($byAts as $row) {
                $r = $row['eligibleThankYouRate'] ?? null;
                $rp = is_numeric($r) ? round(((float) $r) * 100, 1).'%' : 'n/a';
                $lines[] = '| '.$row['ats'].' | '.$row['eligibleAttempts'].' | '.$row['thankYouSuccesses'].' | '.$rp.' |';
            }
        }

        $lines[] = '';
        $lines[] = '## Top stop reasons (eligible failures)';
        $lines[] = '';
        /** @var list<array{code: string, count: int}> $stops */
        $stops = is_array($live['topStopReasons'] ?? null) ? $live['topStopReasons'] : [];
        if ($stops === []) {
            $lines[] = '_None._';
        } else {
            foreach ($stops as $stop) {
                $lines[] = '- `'.$stop['code'].'`: '.$stop['count'];
            }
        }

        $lines[] = '';
        $lines[] = '## Plan 43 signals (eligible)';
        $lines[] = '';
        /** @var array<string, int> $signals */
        $signals = is_array($live['plan43Signals'] ?? null) ? $live['plan43Signals'] : [];
        foreach ([
            'submitClicked' => 'submit_clicked',
            'captchaResolveResolved' => 'captcha_resolve.resolved',
            'resumeMidFlow' => 'resume mid_flow',
            'resumeConfirmOnly' => 'resume confirm_only',
            'softgardenCvNotReady' => 'softgarden_cv_not_ready',
            'confirmationNotFound' => 'confirmation_not_found',
        ] as $key => $label) {
            $lines[] = '- '.$label.': '.($signals[$key] ?? 0);
        }

        $lines[] = '';
        $lines[] = '## Staff residual (Plan 45)';
        $lines[] = '';
        /** @var array<string, mixed> $residual */
        $residual = is_array($live['staffResidual'] ?? null) ? $live['staffResidual'] : [];
        $resRate = $residual['residualChallengeRate'] ?? null;
        $resPct = is_numeric($resRate) ? round(((float) $resRate) * 100, 1).'%' : 'n/a';
        $lines[] = '- Residual challenge rate (login/2FA/unsolved captcha ÷ eligible): **'.$resPct.'**';
        $lines[] = '- Residual challenge count: '.($residual['residualChallengeCount'] ?? 0);
        $lines[] = '- Non-residual cookie_wall challenges: '.($residual['nonResidualChallengeCount'] ?? 0);
        $lines[] = '- Open missing_info blocks (profile Staff, not wall residual): '.($residual['missingInfoOpenBlocks'] ?? 0);
        /** @var array<string, int> $rk */
        $rk = is_array($residual['residualKinds'] ?? null) ? $residual['residualKinds'] : [];
        $lines[] = '- Residual kinds: login_wall='.($rk['login_wall'] ?? 0).', two_factor='.($rk['two_factor'] ?? 0).', captcha='.($rk['captcha'] ?? 0);

        $cohort = $payload['cohort'] ?? null;
        if (is_array($cohort)) {
            $lines[] = '';
            $lines[] = '## Cohort file';
            $lines[] = '';
            $lines[] = '- Week: '.($cohort['week'] ?? 'n/a');
            $lines[] = '- Listing IDs: '.json_encode($cohort['listing_ids'] ?? []);
            $lines[] = '- Application IDs: '.json_encode($cohort['application_ids'] ?? []);
            if (! empty($cohort['notes'])) {
                $lines[] = '- Notes: '.$cohort['notes'];
            }
        }

        $lines[] = '';
        $lines[] = 'Fixtures/soak are **not** the go-live gate. Live thank-you % is.';
        $lines[] = '';

        return implode("\n", $lines);
    }
}
