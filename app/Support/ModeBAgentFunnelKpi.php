<?php

namespace App\Support;

use App\Models\ApplyAttempt;
use Illuminate\Support\Collection;

/**
 * Phase 6 — agent funnel + AI budget pressure from form_plan stamps.
 */
final class ModeBAgentFunnelKpi
{
    public const STAGES = [
        'landing',
        'entry_cta',
        'ats_adopt',
        'form_ready',
        'submitted',
        'thank_you',
    ];

    public function __construct(
        private readonly ModeBThankYouKpi $thankYou = new ModeBThankYouKpi,
    ) {}

    /**
     * @return array{
     *     windowDays: int,
     *     eligibleAttempts: int,
     *     reached: array<string, int>,
     *     dropOff: list<array{stage: string, count: int}>,
     *     afterEntryCta: array{reached: int, lost: int, lostRate: float|null},
     *     aiCost: array{
     *         attemptsWithBudget: int,
     *         avgBudgetUsed: float|null,
     *         p95BudgetUsed: float|null,
     *         atOrOverMax: int,
     *         budgetExhaustedStops: int
     *     }
     * }
     */
    public function snapshot(int $windowDays): array
    {
        /** @var Collection<int, ApplyAttempt> $attempts */
        $attempts = ApplyAttempt::query()
            ->with(['application.listing:id,apply_url,url'])
            ->where('created_at', '>=', now()->subDays($windowDays))
            ->orderByDesc('id')
            ->get(['id', 'application_id', 'kind', 'confirmation_reference', 'stop_reason', 'form_plan', 'created_at']);

        $eligible = $attempts->filter(fn (ApplyAttempt $attempt): bool => $this->thankYou->isEligible($attempt))->values();

        $reached = [];
        foreach (self::STAGES as $stage) {
            $reached[$stage] = 0;
        }
        $dropCounts = [];
        $entryReached = 0;
        $entryLost = 0;
        $budgetUsedSamples = [];
        $atOrOverMax = 0;
        $budgetExhaustedStops = 0;
        $attemptsWithBudget = 0;

        foreach ($eligible as $attempt) {
            $plan = is_array($attempt->form_plan) ? $attempt->form_plan : [];
            $funnel = is_array($plan['funnel'] ?? null) ? $plan['funnel'] : [];
            $reachedList = is_array($funnel['reached'] ?? null) ? $funnel['reached'] : [];
            $reachedSet = [];
            foreach ($reachedList as $stage) {
                if (! is_string($stage)) {
                    continue;
                }
                $key = strtolower(trim($stage));
                if (in_array($key, self::STAGES, true)) {
                    $reachedSet[$key] = true;
                    $reached[$key]++;
                }
            }

            // Infer landing if funnel missing but attempt is eligible (legacy plans).
            if ($reachedSet === [] && $plan !== []) {
                $reached['landing']++;
                $reachedSet['landing'] = true;
            }

            $drop = is_string($funnel['drop_stage'] ?? null) ? strtolower(trim($funnel['drop_stage'])) : '';
            if ($drop === '' && ! isset($reachedSet['thank_you'])) {
                $drop = $this->inferDropStage($reachedSet);
            }
            if ($drop !== '' && in_array($drop, self::STAGES, true)) {
                $dropCounts[$drop] = ($dropCounts[$drop] ?? 0) + 1;
            }

            if (isset($reachedSet['entry_cta'])) {
                $entryReached++;
                if (! isset($reachedSet['thank_you']) && ! $this->thankYou->isThankYouSuccess($attempt)) {
                    $entryLost++;
                }
            }

            $aiTotal = is_array($plan['ai_total'] ?? null) ? $plan['ai_total'] : [];
            $used = $this->nullableNumber($aiTotal['budget_used'] ?? null);
            $max = $this->nullableNumber($aiTotal['budget_max'] ?? null);
            if ($used !== null) {
                $attemptsWithBudget++;
                $budgetUsedSamples[] = $used;
                if ($max !== null && $used >= $max) {
                    $atOrOverMax++;
                }
            }

            $stop = strtolower(trim((string) $attempt->stop_reason));
            if ($stop === 'agent_budget_exhausted' || str_starts_with($stop, 'agent_budget_exhausted:')) {
                $budgetExhaustedStops++;
            }
        }

        $dropOff = [];
        foreach (self::STAGES as $stage) {
            if (($dropCounts[$stage] ?? 0) > 0) {
                $dropOff[] = ['stage' => $stage, 'count' => (int) $dropCounts[$stage]];
            }
        }
        usort($dropOff, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        sort($budgetUsedSamples);
        $avg = $budgetUsedSamples === []
            ? null
            : round(array_sum($budgetUsedSamples) / count($budgetUsedSamples), 2);
        $p95 = $budgetUsedSamples === []
            ? null
            : round($budgetUsedSamples[(int) max(0, (int) ceil(count($budgetUsedSamples) * 0.95) - 1)], 2);

        return [
            'windowDays' => $windowDays,
            'eligibleAttempts' => $eligible->count(),
            'reached' => $reached,
            'dropOff' => $dropOff,
            'afterEntryCta' => [
                'reached' => $entryReached,
                'lost' => $entryLost,
                'lostRate' => $entryReached > 0 ? round($entryLost / $entryReached, 4) : null,
            ],
            'aiCost' => [
                'attemptsWithBudget' => $attemptsWithBudget,
                'avgBudgetUsed' => $avg,
                'p95BudgetUsed' => $p95,
                'atOrOverMax' => $atOrOverMax,
                'budgetExhaustedStops' => $budgetExhaustedStops,
            ],
        ];
    }

    /**
     * @param  array<string, true>  $reachedSet
     */
    private function inferDropStage(array $reachedSet): string
    {
        foreach (self::STAGES as $stage) {
            if (! isset($reachedSet[$stage])) {
                return $stage;
            }
        }

        return 'thank_you';
    }

    private function nullableNumber(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        return null;
    }
}
