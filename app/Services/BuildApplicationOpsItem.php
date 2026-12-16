<?php

namespace App\Services;

use App\Enums\DocArtifactKind;
use App\Models\Application;
use App\Models\ApplicationDocSend;
use App\Models\ApplyAttempt;
use App\Models\ApplyStaffSession;
use App\Models\BlockEvent;
use App\Models\DocArtifact;
use App\Models\SiteIdentity;
use App\Support\MissingInfoProfileTargets;
use App\Support\ModeBFailureCatalog;
use Illuminate\Support\Collection;

class BuildApplicationOpsItem
{
    public const ATTEMPTS_CAP = 5;

    public function __construct(
        private readonly BuildApplyStaffSessionOpsItem $buildStaffSession = new BuildApplyStaffSessionOpsItem,
    ) {}

    /**
     * @return array{
     *     id: int,
     *     status: string,
     *     site: string,
     *     userId: int,
     *     userName: string|null,
     *     userEmail: string|null,
     *     listingId: int,
     *     listingTitle: string|null,
     *     listingSource: string|null,
     *     listingCity: string|null,
     *     candidateListingMatchId: int|null,
     *     matchStatus: string|null,
     *     hardSkipReason: string|null,
     *     docsFailureCode: string|null,
     *     hasCv: bool,
     *     hasCover: bool,
     *     docsRule: string|null,
     *     cvCacheHit: bool|null,
     *     sendCount: int,
     *     companyApplyUrl: string|null,
     *     currentApplyUrl: string|null,
     *     blockPaused: bool,
     *     lastAttemptKind: string|null,
     *     manuallyCompletedAt: string|null,
     *     manuallyCompletedById: int|null,
     *     updatedAt: string|null,
     *     attempts: list<array{kind: string|null, stopReason: string|null, failureCode: string|null, failureLabel: string|null, createdAt: string|null, stopScene: string|null, lastCtaLabel: string|null, agentHost: string|null, applyHandoffUrl: string|null, funnelDropStage: string|null, funnelReached: list<string>, openTargets: list<array{url: string, kind: string}>, aiBudgetUsed: int|null, aiBudgetMax: int|null}>
     * }
     */
    public function handle(Application $application): array
    {
        $application->loadMissing(['user.profile', 'listing', 'candidateListingMatch', 'docArtifacts', 'applyAttempts']);

        $user = $application->user;
        $profile = $user?->profile;
        $listing = $application->listing;
        $match = $application->candidateListingMatch;
        $artifacts = $application->docArtifacts;
        $companyApplyUrl = $listing?->apply_url ?: $listing?->url;
        $attempts = $this->attemptsPayload($application->applyAttempts);
        $lastAttemptKind = $attempts[0]['kind'] ?? null;
        $currentApplyUrl = self::nullableTrim($attempts[0]['applyHandoffUrl'] ?? null)
            ?? self::agentHostToUrl($attempts[0]['agentHost'] ?? null)
            ?? (is_string($companyApplyUrl) && $companyApplyUrl !== '' ? $companyApplyUrl : null);

        $blockPaused = BlockEvent::query()
            ->where('application_id', $application->id)
            ->whereNull('resolved_at')
            ->exists();

        $openBlockKind = BlockEvent::query()
            ->where('application_id', $application->id)
            ->whereNull('resolved_at')
            ->orderByDesc('id')
            ->value('observed_kind');

        // Include abandoned so Staff still sees why live died (capacity / worker_gone).
        $staffSessionModel = ApplyStaffSession::query()
            ->where('application_id', $application->id)
            ->whereIn('status', [
                ApplyStaffSession::STATUS_WAITING_STAFF,
                ApplyStaffSession::STATUS_STAFF_CONNECTED,
                ApplyStaffSession::STATUS_RESUMING,
                ApplyStaffSession::STATUS_EXPIRED,
                ApplyStaffSession::STATUS_ABANDONED,
            ])
            ->orderByDesc('id')
            ->first();

        $siteIdentityId = SiteIdentity::query()
            ->where('user_id', $application->user_id)
            ->where('site', $application->site)
            ->value('id');

        $missingInfo = $this->missingInfoPayload(
            (int) $application->user_id,
            $attempts[0] ?? null,
            $application->applyAttempts->sortByDesc(static fn (ApplyAttempt $a): int => (int) $a->id)->first(),
        );

        return [
            'id' => $application->id,
            'status' => $application->status->value,
            'site' => $application->site,
            'userId' => $application->user_id,
            'userName' => $user?->name,
            'userEmail' => $user?->email,
            'contact' => [
                'phone' => self::nullableTrim($profile?->phone),
                'street' => self::nullableTrim($profile?->street),
                'houseNumber' => self::nullableTrim($profile?->house_number),
                'postalCode' => self::nullableTrim($profile?->postal_code),
                'residenceCity' => self::nullableTrim($profile?->residence_city),
            ],
            // Needed so queue missing_info can merge Label: value lines without wiping About.
            'about' => self::nullableTrim($profile?->about) ?? '',
            'workResidenceNote' => self::nullableTrim($profile?->work_residence_note) ?? '',
            'preferredOccupation' => self::nullableTrim($profile?->preferred_occupation) ?? '',
            'listingId' => $application->listing_id,
            'listingTitle' => $listing?->title,
            'listingSource' => $listing?->source,
            'listingCity' => $listing?->city,
            'candidateListingMatchId' => $application->candidate_listing_match_id,
            'matchStatus' => $match?->status->value,
            'hardSkipReason' => $match?->hard_skip_reason?->value,
            'docsFailureCode' => $application->docs_failure_code,
            'hasCv' => $artifacts->contains(
                static fn ($artifact): bool => $artifact->kind === DocArtifactKind::Cv,
            ),
            'hasCover' => $artifacts->contains(
                static fn ($artifact): bool => $artifact->kind === DocArtifactKind::Cover,
            ),
            'docsRule' => $this->docsRule($artifacts),
            'cvCacheHit' => $this->cvCacheHit($artifacts),
            'sendCount' => ApplicationDocSend::query()
                ->where('application_id', $application->id)
                ->count(),
            // Plan 27 — Staff opens the same company apply page to finish by hand.
            'companyApplyUrl' => is_string($companyApplyUrl) && $companyApplyUrl !== ''
                ? $companyApplyUrl
                : null,
            // Phase 6 — prefer ATS handoff / live host over marketing listing URL.
            'currentApplyUrl' => $currentApplyUrl,
            'blockPaused' => $blockPaused,
            'openBlockKind' => is_string($openBlockKind) ? $openBlockKind : null,
            'siteIdentityId' => $siteIdentityId !== null ? (int) $siteIdentityId : null,
            'staffSession' => $staffSessionModel instanceof ApplyStaffSession
                ? $this->buildStaffSession->handle($staffSessionModel)
                : null,
            'lastAttemptKind' => $lastAttemptKind,
            'manuallyCompletedAt' => $application->manually_completed_at?->toISOString(),
            'manuallyCompletedById' => $application->manually_completed_by,
            'updatedAt' => $application->updated_at?->toISOString(),
            'attempts' => $attempts,
            'missingInfo' => $missingInfo,
        ];
    }

    /**
     * Milestone 2 — structured Need labels + profile deep-link when latest stop is missing_info.
     *
     * @param  array{kind: string|null, stopReason: string|null, failureCode: string|null, failureLabel: string|null, createdAt: string|null}|null  $latestAttemptRow
     * @return array{
     *   labels: list<string>,
     *   profileTargets: list<string>,
     *   unmappedLabels: list<string>,
     *   profileHref: string,
     *   fields: list<array{
     *     field_id: string|null,
     *     label: string,
     *     type: string,
     *     options: list<string>,
     *     accept: string|null,
     *     reason: string|null
     *   }>
     * }|null
     */
    private function missingInfoPayload(int $applicantId, ?array $latestAttemptRow, ?ApplyAttempt $latestAttemptModel): ?array
    {
        $stop = is_array($latestAttemptRow) ? ($latestAttemptRow['stopReason'] ?? null) : null;
        $labels = MissingInfoProfileTargets::labelsFromStopReason(is_string($stop) ? $stop : null);
        // Credential-only stops (username|password) are login_wall — no About Need card.
        if (
            $labels === []
            && is_string($stop)
            && str_starts_with(strtolower($stop), 'missing_info:')
        ) {
            $rawLabels = [];
            foreach (explode('|', trim(substr($stop, strlen('missing_info:')))) as $chunk) {
                $label = trim($chunk);
                if ($label !== '') {
                    $rawLabels[] = $label;
                }
            }
            $allCredentials = $rawLabels !== [];
            foreach ($rawLabels as $rawLabel) {
                if (! MissingInfoProfileTargets::isCredentialLabel($rawLabel)) {
                    $allCredentials = false;
                    break;
                }
            }
            if ($allCredentials) {
                return null;
            }
        }
        if ($labels === [] && ($latestAttemptRow['failureCode'] ?? null) !== 'missing_info') {
            return null;
        }
        if ($labels === [] && str_starts_with(strtolower((string) $stop), 'missing_info:')) {
            $labels = ['Required field'];
        }
        if ($labels === []) {
            return null;
        }

        $formPlan = is_array($latestAttemptModel?->form_plan) ? $latestAttemptModel->form_plan : null;
        $labels = $this->preferReadableMissingLabels($labels, $formPlan);
        $unmapped = MissingInfoProfileTargets::unmappedLabels($labels);
        $targets = MissingInfoProfileTargets::targetsFor($labels, $formPlan);
        // Pure unmapped stops keep an empty target list; profileHref still highlights About.
        if ($targets === [] && $unmapped === []) {
            $targets = ['about'];
        }

        return [
            'labels' => $labels,
            'profileTargets' => $targets,
            'unmappedLabels' => $unmapped,
            'profileHref' => MissingInfoProfileTargets::profileHref($applicantId, $labels, $targets),
            'fields' => $this->missingInfoFields($labels, $formPlan),
        ];
    }

    /**
     * Typed controls for Staff UI (checkbox/select/file/text) from form_plan.missing + fields.
     *
     * @param  list<string>  $labels
     * @param  array<string, mixed>|null  $formPlan
     * @return list<array{
     *   field_id: string|null,
     *   label: string,
     *   type: string,
     *   options: list<string>,
     *   accept: string|null,
     *   reason: string|null
     * }>
     */
    private function missingInfoFields(array $labels, ?array $formPlan): array
    {
        $planMissing = is_array($formPlan['missing'] ?? null) ? $formPlan['missing'] : [];
        $planFields = is_array($formPlan['fields'] ?? null) ? $formPlan['fields'] : [];
        $fieldById = [];
        $fieldByLabel = [];
        foreach ($planFields as $row) {
            if (! is_array($row)) {
                continue;
            }
            $id = isset($row['id']) && is_string($row['id']) ? $row['id'] : null;
            $label = isset($row['label']) && is_string($row['label']) ? trim($row['label']) : '';
            if ($id !== null) {
                $fieldById[$id] = $row;
            }
            if ($label !== '') {
                $fieldByLabel[mb_strtolower($label)] = $row;
            }
        }

        $byLabelFromMissing = [];
        foreach ($planMissing as $row) {
            if (! is_array($row)) {
                continue;
            }
            $label = isset($row['label']) && is_string($row['label']) ? trim($row['label']) : '';
            if ($label === '') {
                continue;
            }
            $byLabelFromMissing[mb_strtolower($label)] = $row;
        }

        $out = [];
        $seen = [];
        foreach ($labels as $label) {
            $key = mb_strtolower(trim($label));
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $missingRow = $byLabelFromMissing[$key] ?? null;
            $fieldId = is_array($missingRow) && isset($missingRow['field_id']) && is_string($missingRow['field_id'])
                ? $missingRow['field_id']
                : null;
            $field = ($fieldId !== null ? ($fieldById[$fieldId] ?? null) : null)
                ?? ($fieldByLabel[$key] ?? null);

            $type = 'text';
            if (is_array($missingRow) && isset($missingRow['type']) && is_string($missingRow['type']) && $missingRow['type'] !== '') {
                $type = $missingRow['type'];
            } elseif (is_array($field) && isset($field['type']) && is_string($field['type']) && $field['type'] !== '') {
                $type = $field['type'];
            }

            $options = [];
            if (is_array($missingRow) && isset($missingRow['options']) && is_array($missingRow['options'])) {
                foreach ($missingRow['options'] as $opt) {
                    if (is_string($opt) && $opt !== '') {
                        $options[] = $opt;
                    }
                }
            } elseif (is_array($field) && isset($field['options']) && is_array($field['options'])) {
                foreach ($field['options'] as $opt) {
                    if (is_string($opt) && $opt !== '') {
                        $options[] = $opt;
                    }
                }
            }

            $accept = null;
            if (is_array($missingRow) && isset($missingRow['accept']) && is_string($missingRow['accept'])) {
                $accept = $missingRow['accept'];
            } elseif (is_array($field) && isset($field['accept']) && is_string($field['accept'])) {
                $accept = $field['accept'];
            }

            $reason = is_array($missingRow) && isset($missingRow['reason']) && is_string($missingRow['reason'])
                ? $missingRow['reason']
                : null;

            $out[] = [
                'field_id' => $fieldId,
                'label' => $label,
                'type' => $type,
                'options' => array_values(array_slice($options, 0, 40)),
                'accept' => $accept,
                'reason' => $reason,
            ];
        }

        return $out;
    }

    /**
     * Prefer form_plan.missing labels when the stop_reason only had trap machine codes / opaque ids.
     *
     * @param  list<string>  $labels
     * @param  array<string, mixed>|null  $formPlan
     * @return list<string>
     */
    private function preferReadableMissingLabels(array $labels, ?array $formPlan): array
    {
        $humanized = [];
        foreach ($labels as $label) {
            $h = MissingInfoProfileTargets::humanizeLabel($label);
            if ($h !== '') {
                $humanized[] = $h;
            }
        }
        if ($humanized === []) {
            return $labels;
        }

        $allWeak = true;
        foreach ($labels as $label) {
            if (! MissingInfoProfileTargets::isWeakLabel($label)) {
                $allWeak = false;
                break;
            }
        }
        if (! $allWeak) {
            return array_values(array_unique($humanized));
        }

        $planLabels = [];
        $missing = is_array($formPlan['missing'] ?? null) ? $formPlan['missing'] : [];
        foreach ($missing as $row) {
            if (! is_array($row)) {
                continue;
            }
            $raw = isset($row['label']) && is_string($row['label']) ? trim($row['label']) : '';
            if ($raw === '') {
                continue;
            }
            $h = MissingInfoProfileTargets::humanizeLabel($raw);
            if ($h === '' || MissingInfoProfileTargets::isWeakLabel($raw)) {
                continue;
            }
            if (MissingInfoProfileTargets::isCredentialLabel($h)) {
                continue;
            }
            $planLabels[] = $h;
        }
        if ($planLabels !== []) {
            return array_values(array_unique(array_slice($planLabels, 0, 8)));
        }

        return array_values(array_unique($humanized));
    }

    /**
     * @param  Collection<int, DocArtifact>  $artifacts
     */
    private function docsRule(Collection $artifacts): ?string
    {
        $cover = $artifacts->first(
            static fn (DocArtifact $artifact): bool => $artifact->kind === DocArtifactKind::Cover,
        );
        $cv = $artifacts->first(
            static fn (DocArtifact $artifact): bool => $artifact->kind === DocArtifactKind::Cv,
        );
        $picked = $cover ?? $cv;

        return $picked?->rule?->value;
    }

    /**
     * @param  Collection<int, DocArtifact>  $artifacts
     */
    private function cvCacheHit(Collection $artifacts): ?bool
    {
        $cv = $artifacts->first(
            static fn (DocArtifact $artifact): bool => $artifact->kind === DocArtifactKind::Cv,
        );

        return $cv === null ? null : (bool) $cv->cache_hit;
    }

    /**
     * @param  Collection<int, ApplyAttempt>  $attempts
     * @return list<array{
     *     kind: string|null,
     *     stopReason: string|null,
     *     failureCode: string|null,
     *     failureLabel: string|null,
     *     createdAt: string|null,
     *     stopScene: string|null,
     *     lastCtaLabel: string|null,
     *     agentHost: string|null,
     *     applyHandoffUrl: string|null,
     *     funnelDropStage: string|null,
     *     funnelReached: list<string>,
     *     openTargets: list<array{url: string, kind: string}>,
     *     aiBudgetUsed: int|null,
     *     aiBudgetMax: int|null
     * }>
     */
    private function attemptsPayload(Collection $attempts): array
    {
        return $attempts
            ->sortByDesc(static fn (ApplyAttempt $attempt): int => (int) $attempt->id)
            ->take(self::ATTEMPTS_CAP)
            ->values()
            ->map(static function (ApplyAttempt $attempt): array {
                $mapped = ModeBFailureCatalog::resolve($attempt->stop_reason, $attempt->kind);
                $plan = is_array($attempt->form_plan) ? $attempt->form_plan : [];
                $funnel = is_array($plan['funnel'] ?? null) ? $plan['funnel'] : [];
                $aiTotal = is_array($plan['ai_total'] ?? null) ? $plan['ai_total'] : [];

                return [
                    'kind' => $attempt->kind?->value,
                    'stopReason' => $attempt->stop_reason,
                    // Plan 31 — Staff-readable failure map (EN default for ops JSON).
                    'failureCode' => $attempt->stop_reason !== null && $attempt->stop_reason !== ''
                        ? $mapped['code']
                        : ($attempt->kind?->value),
                    'failureLabel' => $attempt->stop_reason !== null && $attempt->stop_reason !== ''
                        ? $mapped['labelEn']
                        : ($attempt->kind !== null ? $mapped['labelEn'] : null),
                    'createdAt' => $attempt->created_at?->toISOString(),
                    // Phase 0 — scene taxonomy for Staff (no full form_plan dump).
                    'stopScene' => self::nullableTrim($plan['stop_scene'] ?? $plan['scene'] ?? null),
                    'lastCtaLabel' => self::nullableTrim($plan['last_cta'] ?? null),
                    'agentHost' => self::nullableTrim($plan['agent_host'] ?? null),
                    'applyHandoffUrl' => self::nullableTrim($plan['apply_handoff_url'] ?? null),
                    // Phase 6 — funnel + targets + AI budget (slim projection).
                    'funnelDropStage' => self::nullableTrim($funnel['drop_stage'] ?? null),
                    'funnelReached' => self::stringList($funnel['reached'] ?? null),
                    'openTargets' => self::openTargetsPayload($plan['open_targets'] ?? null),
                    'aiBudgetUsed' => self::nullableInt($aiTotal['budget_used'] ?? null),
                    'aiBudgetMax' => self::nullableInt($aiTotal['budget_max'] ?? null),
                ];
            })
            ->all();
    }

    private static function nullableTrim(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private static function nullableInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && is_finite($value)) {
            return (int) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $item) {
            if (! is_string($item)) {
                continue;
            }
            $trimmed = trim($item);
            if ($trimmed !== '') {
                $out[] = $trimmed;
            }
        }

        return array_values($out);
    }

    /**
     * @return list<array{url: string, kind: string}>
     */
    private static function openTargetsPayload(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $row) {
            if (! is_array($row)) {
                continue;
            }
            $url = self::nullableTrim($row['url'] ?? null);
            if ($url === null) {
                continue;
            }
            $kind = self::nullableTrim($row['kind'] ?? null) ?? 'page';
            $out[] = ['url' => $url, 'kind' => $kind];
            if (count($out) >= 6) {
                break;
            }
        }

        return $out;
    }

    private static function agentHostToUrl(?string $host): ?string
    {
        $trimmed = self::nullableTrim($host);
        if ($trimmed === null) {
            return null;
        }
        if (str_contains($trimmed, '://')) {
            return $trimmed;
        }

        return 'https://'.$trimmed;
    }
}
