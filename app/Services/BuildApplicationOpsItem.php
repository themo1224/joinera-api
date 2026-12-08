<?php

namespace App\Services;

use App\Enums\DocArtifactKind;
use App\Models\Application;
use App\Models\ApplicationDocSend;
use App\Models\ApplyAttempt;
use App\Models\BlockEvent;
use App\Models\DocArtifact;
use App\Support\MissingInfoProfileTargets;
use App\Support\ModeBFailureCatalog;
use Illuminate\Support\Collection;

class BuildApplicationOpsItem
{
    public const ATTEMPTS_CAP = 5;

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
     *     blockPaused: bool,
     *     lastAttemptKind: string|null,
     *     manuallyCompletedAt: string|null,
     *     manuallyCompletedById: int|null,
     *     updatedAt: string|null,
     *     attempts: list<array{kind: string|null, stopReason: string|null, failureCode: string|null, failureLabel: string|null, createdAt: string|null}>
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

        $blockPaused = BlockEvent::query()
            ->where('application_id', $application->id)
            ->whereNull('resolved_at')
            ->exists();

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
            'blockPaused' => $blockPaused,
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
     * @return array{labels: list<string>, profileTargets: list<string>, profileHref: string}|null
     */
    private function missingInfoPayload(int $applicantId, ?array $latestAttemptRow, ?ApplyAttempt $latestAttemptModel): ?array
    {
        $stop = is_array($latestAttemptRow) ? ($latestAttemptRow['stopReason'] ?? null) : null;
        $labels = MissingInfoProfileTargets::labelsFromStopReason(is_string($stop) ? $stop : null);
        if ($labels === [] && ($latestAttemptRow['failureCode'] ?? null) !== 'missing_info') {
            return null;
        }
        if ($labels === [] && str_starts_with(strtolower((string) $stop), 'missing_info:')) {
            $labels = ['required fields'];
        }
        if ($labels === []) {
            return null;
        }

        $formPlan = is_array($latestAttemptModel?->form_plan) ? $latestAttemptModel->form_plan : null;
        $targets = MissingInfoProfileTargets::targetsFor($labels, $formPlan);
        if ($targets === []) {
            $targets = ['about'];
        }

        return [
            'labels' => $labels,
            'profileTargets' => $targets,
            'profileHref' => MissingInfoProfileTargets::profileHref($applicantId, $labels, $targets),
        ];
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
     * @return list<array{kind: string|null, stopReason: string|null, failureCode: string|null, failureLabel: string|null, createdAt: string|null}>
     */
    private function attemptsPayload(Collection $attempts): array
    {
        return $attempts
            ->sortByDesc(static fn (ApplyAttempt $attempt): int => (int) $attempt->id)
            ->take(self::ATTEMPTS_CAP)
            ->values()
            ->map(static function (ApplyAttempt $attempt): array {
                $mapped = ModeBFailureCatalog::resolve($attempt->stop_reason, $attempt->kind);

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
}
