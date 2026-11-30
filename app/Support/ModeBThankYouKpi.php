<?php

namespace App\Support;

use App\Enums\ApplyAttemptKind;
use App\Models\ApplyAttempt;
use App\Models\BlockEvent;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ModeBThankYouKpi
{
    public function __construct(
        private readonly AtsHintFromUrl $atsHint = new AtsHintFromUrl,
    ) {}

    /**
     * @return array{
     *     windowDays: int,
     *     eligibleAttempts: int,
     *     thankYouSuccesses: int,
     *     eligibleThankYouRate: float|null,
     *     challengeOnEligibleRate: float|null,
     *     topStopReasons: list<array{code: string, count: int}>,
     *     byAts: list<array{
     *         ats: string,
     *         eligibleAttempts: int,
     *         thankYouSuccesses: int,
     *         eligibleThankYouRate: float|null,
     *         topStopReasons: list<array{code: string, count: int}>
     *     }>,
     *     softgardenSlice: array{
     *         eligibleAttempts: int,
     *         thankYouSuccesses: int,
     *         eligibleThankYouRate: float|null,
     *         topStopReasons: list<array{code: string, count: int}>,
     *         meetsStretchTarget: bool|null
     *     },
     *     plan43Signals: array{
     *         submitClicked: int,
     *         captchaResolveResolved: int,
     *         resumeMidFlow: int,
     *         resumeConfirmOnly: int,
     *         softgardenCvNotReady: int,
     *         confirmationNotFound: int
     *     },
     *     staffResidual: array{
     *         residualChallengeCount: int,
     *         residualChallengeRate: float|null,
     *         nonResidualChallengeCount: int,
     *         residualKinds: array{login_wall: int, two_factor: int, captcha: int},
     *         nonResidualKinds: array{cookie_wall: int},
     *         openBlocksByKind: list<array{kind: string, count: int}>,
     *         missingInfoOpenBlocks: int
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

        $eligible = $attempts->filter(fn (ApplyAttempt $attempt): bool => $this->isEligible($attempt))->values();
        $eligibleCount = $eligible->count();

        $thankYouSuccesses = $eligible
            ->filter(fn (ApplyAttempt $attempt): bool => $this->isThankYouSuccess($attempt))
            ->count();

        $challengeCount = $eligible
            ->filter(fn (ApplyAttempt $attempt): bool => $attempt->kind === ApplyAttemptKind::Challenge)
            ->count();

        $topStopReasons = $this->topStopReasons($eligible);

        $byAts = $this->byAtsBreakdown($eligible);
        $softgardenEligible = $eligible->filter(
            fn (ApplyAttempt $attempt): bool => $this->atsHint->isSoftgardenCurated($this->resolveAts($attempt))
        )->values();
        $softgardenSuccesses = $softgardenEligible
            ->filter(fn (ApplyAttempt $attempt): bool => $this->isThankYouSuccess($attempt))
            ->count();
        $softgardenCount = $softgardenEligible->count();
        $softgardenRate = $softgardenCount > 0 ? round($softgardenSuccesses / $softgardenCount, 4) : null;

        return [
            'windowDays' => $windowDays,
            'eligibleAttempts' => $eligibleCount,
            'thankYouSuccesses' => $thankYouSuccesses,
            'eligibleThankYouRate' => $eligibleCount > 0 ? round($thankYouSuccesses / $eligibleCount, 4) : null,
            'challengeOnEligibleRate' => $eligibleCount > 0 ? round($challengeCount / $eligibleCount, 4) : null,
            'topStopReasons' => $topStopReasons,
            'byAts' => $byAts,
            'softgardenSlice' => [
                'eligibleAttempts' => $softgardenCount,
                'thankYouSuccesses' => $softgardenSuccesses,
                'eligibleThankYouRate' => $softgardenRate,
                'topStopReasons' => $this->topStopReasons($softgardenEligible),
                'meetsStretchTarget' => $softgardenCount > 0 ? ($softgardenRate !== null && $softgardenRate >= 0.8) : null,
            ],
            'plan43Signals' => $this->plan43Signals($eligible),
            'staffResidual' => $this->staffResidual($eligible, $eligibleCount),
        ];
    }

    /**
     * Plan 45 — wall residual = login_wall / two_factor / captcha among eligible challenges.
     * cookie_wall is non-residual; missing_info BlockEvents are profile Staff (separate count).
     *
     * @param  Collection<int, ApplyAttempt>  $eligible
     * @return array{
     *     residualChallengeCount: int,
     *     residualChallengeRate: float|null,
     *     nonResidualChallengeCount: int,
     *     residualKinds: array{login_wall: int, two_factor: int, captcha: int},
     *     nonResidualKinds: array{cookie_wall: int},
     *     openBlocksByKind: list<array{kind: string, count: int}>,
     *     missingInfoOpenBlocks: int
     * }
     */
    private function staffResidual(Collection $eligible, int $eligibleCount): array
    {
        $residualKinds = [
            BlockEvent::KIND_LOGIN_WALL => 0,
            BlockEvent::KIND_TWO_FACTOR => 0,
            BlockEvent::KIND_CAPTCHA => 0,
        ];
        $nonResidualKinds = [
            BlockEvent::KIND_COOKIE_WALL => 0,
        ];

        $challenges = $eligible->filter(
            fn (ApplyAttempt $attempt): bool => $attempt->kind === ApplyAttemptKind::Challenge
        );

        foreach ($challenges as $attempt) {
            $code = $this->normalizeStopReason($attempt->stop_reason);
            if ($code === '') {
                $code = BlockEvent::KIND_CAPTCHA;
            }
            if (array_key_exists($code, $residualKinds)) {
                $residualKinds[$code]++;
            } elseif (array_key_exists($code, $nonResidualKinds)) {
                $nonResidualKinds[$code]++;
            }
        }

        $residualCount = array_sum($residualKinds);
        $nonResidualCount = array_sum($nonResidualKinds);

        $openByKind = BlockEvent::query()
            ->whereNull('resolved_at')
            ->selectRaw('observed_kind, count(*) as c')
            ->groupBy('observed_kind')
            ->pluck('c', 'observed_kind')
            ->map(fn ($count): int => (int) $count)
            ->all();

        $openBlocksByKind = collect($openByKind)
            ->map(fn (int $count, string $kind): array => ['kind' => $kind, 'count' => $count])
            ->values()
            ->sort(function (array $a, array $b): int {
                return $b['count'] <=> $a['count'] ?: strcmp($a['kind'], $b['kind']);
            })
            ->values()
            ->all();

        return [
            'residualChallengeCount' => $residualCount,
            'residualChallengeRate' => $eligibleCount > 0 ? round($residualCount / $eligibleCount, 4) : null,
            'nonResidualChallengeCount' => $nonResidualCount,
            'residualKinds' => $residualKinds,
            'nonResidualKinds' => $nonResidualKinds,
            'openBlocksByKind' => $openBlocksByKind,
            'missingInfoOpenBlocks' => (int) ($openByKind[BlockEvent::KIND_MISSING_INFO] ?? 0),
        ];
    }

    public function isEligible(ApplyAttempt $attempt): bool
    {
        if ($this->isIneligibleStopReason($attempt->stop_reason)) {
            return false;
        }

        if ($this->isThankYouSuccess($attempt)) {
            return true;
        }

        return $this->hasFormEvidence($attempt);
    }

    public function isThankYouSuccess(ApplyAttempt $attempt): bool
    {
        return $attempt->kind === ApplyAttemptKind::Success
            && is_string($attempt->confirmation_reference)
            && trim($attempt->confirmation_reference) !== '';
    }

    public function isIneligibleStopReason(?string $stopReason): bool
    {
        $code = $this->normalizeStopReason($stopReason);

        if ($code === '') {
            return false;
        }

        if (Str::startsWith($code, 'external_apply')) {
            return true;
        }

        return in_array($code, [
            'missing_company_apply_url',
            'board_only_apply_url',
            'homepage_only_apply_url',
            'weak_company_apply_url',
            'apply_url_not_found',
            'cap_reached',
            'site_cooldown',
            'profile_not_approved',
            'profile_incomplete',
            'mailbox_not_ready',
            'missing_artifacts',
            'missing_apply_email',
            'no_healthy_site',
        ], true);
    }

    public function resolveAts(ApplyAttempt $attempt): string
    {
        $plan = is_array($attempt->form_plan) ? $attempt->form_plan : [];

        if (isset($plan['ats_hint']) && is_string($plan['ats_hint']) && trim($plan['ats_hint']) !== '') {
            $normalized = $this->atsHint->normalizeHint($plan['ats_hint']);
            if ($normalized !== AtsHintFromUrl::BUCKET_OTHER || strtolower(trim($plan['ats_hint'])) === AtsHintFromUrl::BUCKET_OTHER) {
                return $normalized;
            }
        }

        $listingUrl = $attempt->application?->listing?->apply_url
            ?? $attempt->application?->listing?->url
            ?? null;
        if (is_string($listingUrl) && trim($listingUrl) !== '') {
            $fromListing = $this->atsHint->infer($listingUrl);
            if ($fromListing !== AtsHintFromUrl::BUCKET_OTHER) {
                return $fromListing;
            }
        }

        $pageUrl = $plan['page']['url'] ?? null;
        if (is_string($pageUrl) && trim($pageUrl) !== '') {
            return $this->atsHint->infer($pageUrl);
        }

        if (is_string($listingUrl) && trim($listingUrl) !== '') {
            return $this->atsHint->infer($listingUrl);
        }

        return AtsHintFromUrl::BUCKET_OTHER;
    }

    private function hasFormEvidence(ApplyAttempt $attempt): bool
    {
        if (! is_array($attempt->form_plan) || $attempt->form_plan === []) {
            return false;
        }

        $keys = [
            'steps',
            'answers',
            'fill',
            'missing',
            'uploads',
            'confirmation',
            'layout_fallbacks',
            'block',
            'cookie_consent',
            'ai_form_map',
            'ai_step_nav',
            'resume',
        ];

        foreach ($keys as $key) {
            if (array_key_exists($key, $attempt->form_plan)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, ApplyAttempt>  $eligible
     * @return list<array{
     *     ats: string,
     *     eligibleAttempts: int,
     *     thankYouSuccesses: int,
     *     eligibleThankYouRate: float|null,
     *     topStopReasons: list<array{code: string, count: int}>
     * }>
     */
    private function byAtsBreakdown(Collection $eligible): array
    {
        $grouped = $eligible->groupBy(fn (ApplyAttempt $attempt): string => $this->resolveAts($attempt));

        $rows = [];
        foreach (AtsHintFromUrl::ALL_BUCKETS as $bucket) {
            /** @var Collection<int, ApplyAttempt> $slice */
            $slice = $grouped->get($bucket, collect())->values();
            if ($slice->isEmpty()) {
                continue;
            }

            $successes = $slice->filter(fn (ApplyAttempt $attempt): bool => $this->isThankYouSuccess($attempt))->count();
            $count = $slice->count();
            $rows[] = [
                'ats' => $bucket,
                'eligibleAttempts' => $count,
                'thankYouSuccesses' => $successes,
                'eligibleThankYouRate' => $count > 0 ? round($successes / $count, 4) : null,
                'topStopReasons' => $this->topStopReasons($slice),
            ];
        }

        return $rows;
    }

    /**
     * @param  Collection<int, ApplyAttempt>  $eligible
     * @return array{
     *     submitClicked: int,
     *     captchaResolveResolved: int,
     *     resumeMidFlow: int,
     *     resumeConfirmOnly: int,
     *     softgardenCvNotReady: int,
     *     confirmationNotFound: int
     * }
     */
    private function plan43Signals(Collection $eligible): array
    {
        $submitClicked = 0;
        $captchaResolved = 0;
        $resumeMidFlow = 0;
        $resumeConfirmOnly = 0;
        $cvNotReady = 0;
        $confirmationNotFound = 0;

        foreach ($eligible as $attempt) {
            $plan = is_array($attempt->form_plan) ? $attempt->form_plan : [];

            if (($plan['submit_clicked'] ?? false) === true) {
                $submitClicked++;
            }

            if (($plan['captcha_resolve']['resolved'] ?? false) === true) {
                $captchaResolved++;
            }

            $resumeMode = $plan['resume']['mode'] ?? null;
            if ($resumeMode === 'mid_flow') {
                $resumeMidFlow++;
            } elseif ($resumeMode === 'confirm_only') {
                $resumeConfirmOnly++;
            }

            $stop = $this->normalizeStopReason($attempt->stop_reason);
            if ($stop === 'softgarden_cv_not_ready') {
                $cvNotReady++;
            }
            if ($stop === 'confirmation_not_found') {
                $confirmationNotFound++;
            }
        }

        return [
            'submitClicked' => $submitClicked,
            'captchaResolveResolved' => $captchaResolved,
            'resumeMidFlow' => $resumeMidFlow,
            'resumeConfirmOnly' => $resumeConfirmOnly,
            'softgardenCvNotReady' => $cvNotReady,
            'confirmationNotFound' => $confirmationNotFound,
        ];
    }

    /**
     * @param  Collection<int, ApplyAttempt>  $attempts
     * @return list<array{code: string, count: int}>
     */
    private function topStopReasons(Collection $attempts): array
    {
        return $attempts
            ->filter(fn (ApplyAttempt $attempt): bool => ! $this->isThankYouSuccess($attempt))
            ->map(fn (ApplyAttempt $attempt): string => $this->normalizeStopReason($attempt->stop_reason))
            ->filter(fn (string $code): bool => $code !== '')
            ->countBy()
            ->map(fn (int $count, string $code): array => [
                'code' => $code,
                'count' => $count,
            ])
            ->values()
            ->sort(function (array $a, array $b): int {
                // Count desc, then code asc (stable across PHP/collections).
                return $b['count'] <=> $a['count'] ?: strcmp($a['code'], $b['code']);
            })
            ->take(8)
            ->values()
            ->all();
    }

    private function normalizeStopReason(?string $stopReason): string
    {
        $value = strtolower(trim((string) $stopReason));
        if ($value === '') {
            return '';
        }

        if (str_starts_with($value, 'missing_info:')) {
            return 'missing_info';
        }

        if (str_contains($value, ':')) {
            [$prefix] = explode(':', $value, 2);
            if ($prefix !== '') {
                return $prefix;
            }
        }

        return $value;
    }
}
