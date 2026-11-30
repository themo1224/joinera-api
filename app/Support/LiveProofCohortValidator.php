<?php

namespace App\Support;

use App\Models\Listing;

/**
 * Plan 44 / Week 1 — pre-queue cohort ledger checks (ops ledger only; KPI stays attempt-based).
 */
final class LiveProofCohortValidator
{
    public const TARGET_N = 25;

    public const SOFTGARDEN_TARGET = 8;

    /** Preferred Softgarden/swisslife form path cues (ops still confirms uncertain). */
    private const FORM_PATH_LIKELY_RE = '/(bewerbung|applyonline|\/job\/|\/apply\/|applicationmethods)/i';

    public function __construct(
        private readonly AtsHintFromUrl $atsHint = new AtsHintFromUrl,
    ) {}

    /**
     * @return 'likely'|'uncertain'
     */
    public function formPathHint(?string $url): string
    {
        $value = trim((string) $url);
        if ($value === '') {
            return 'uncertain';
        }

        $path = (string) (parse_url($value, PHP_URL_PATH) ?: '');
        $query = (string) (parse_url($value, PHP_URL_QUERY) ?: '');

        return preg_match(self::FORM_PATH_LIKELY_RE, $path.'?'.$query) === 1
            ? 'likely'
            : 'uncertain';
    }

    /**
     * Validate cohort.json payload against DB listings.
     *
     * @param  array<string, mixed>  $cohort
     * @return array{
     *     ok: bool,
     *     target_n: int,
     *     softgarden_target: int,
     *     listing_count: int,
     *     softgarden_curated_count: int,
     *     meets_total: bool,
     *     meets_softgarden: bool,
     *     errors: list<string>,
     *     softgarden_listing_ids: list<int>,
     *     rejected_in_cohort: list<array{listing_id: int, reason: string}>
     * }
     */
    public function validate(array $cohort): array
    {
        $targetN = max(1, (int) ($cohort['target_n'] ?? self::TARGET_N));
        $softgardenTarget = max(1, (int) ($cohort['softgarden_target'] ?? self::SOFTGARDEN_TARGET));

        $rawIds = $cohort['listing_ids'] ?? [];
        if (! is_array($rawIds)) {
            $rawIds = [];
        }

        $listingIds = [];
        foreach ($rawIds as $id) {
            if (is_numeric($id)) {
                $listingIds[] = (int) $id;
            }
        }
        $listingIds = array_values(array_unique($listingIds));

        $errors = [];
        $softgardenIds = [];
        $rejectedInCohort = [];

        if ($listingIds === []) {
            $errors[] = 'listing_ids is empty — copy docs/live-proof/cohort.example.json and fill usable company form listing IDs';
        }

        $listings = $listingIds === []
            ? collect()
            : Listing::query()
                ->whereIn('id', $listingIds)
                ->get(['id', 'source', 'apply_url', 'title'])
                ->keyBy('id');

        foreach ($listingIds as $id) {
            /** @var Listing|null $listing */
            $listing = $listings->get($id);
            if ($listing === null) {
                $errors[] = "listing_id {$id} not found";
                $rejectedInCohort[] = ['listing_id' => $id, 'reason' => 'listing_not_found'];

                continue;
            }

            $source = (string) ($listing->source ?? '');
            $url = is_string($listing->apply_url) ? $listing->apply_url : null;
            $issue = ApplyUrlPreference::companyApplyUrlIssue($source, $url);
            if ($issue !== null) {
                $errors[] = "listing_id {$id}: {$issue}";
                $rejectedInCohort[] = ['listing_id' => $id, 'reason' => $issue];

                continue;
            }

            $ats = $this->atsHint->infer($url);
            if ($this->atsHint->isSoftgardenCurated($ats)) {
                $softgardenIds[] = $id;
            }
        }

        $listingCount = count($listingIds);
        $softgardenCount = count($softgardenIds);
        $meetsTotal = $listingCount >= $targetN;
        $meetsSoftgarden = $softgardenCount >= $softgardenTarget;

        if (! $meetsTotal) {
            $errors[] = "listing_ids count {$listingCount} < target_n {$targetN}";
        }
        if (! $meetsSoftgarden) {
            $errors[] = "softgarden curated (softgarden+swisslife usable) {$softgardenCount} < softgarden_target {$softgardenTarget}";
        }

        return [
            'ok' => $errors === [] && $meetsTotal && $meetsSoftgarden,
            'target_n' => $targetN,
            'softgarden_target' => $softgardenTarget,
            'listing_count' => $listingCount,
            'softgarden_curated_count' => $softgardenCount,
            'meets_total' => $meetsTotal,
            'meets_softgarden' => $meetsSoftgarden,
            'errors' => $errors,
            'softgarden_listing_ids' => $softgardenIds,
            'rejected_in_cohort' => $rejectedInCohort,
        ];
    }

    /**
     * Classify a listing row for inventory (accept usable company URLs; else reject with reason).
     *
     * @return array{
     *     id: int,
     *     ats: string,
     *     apply_url: string,
     *     title: string,
     *     source: string,
     *     form_path_hint: 'likely'|'uncertain',
     *     softgarden_curated: bool,
     *     usable: bool,
     *     reject_reason: string|null
     * }
     */
    public function classifyListing(Listing $listing): array
    {
        $source = (string) ($listing->source ?? '');
        $url = is_string($listing->apply_url) ? trim($listing->apply_url) : '';
        $ats = $this->atsHint->infer($url !== '' ? $url : null);
        $issue = ApplyUrlPreference::companyApplyUrlIssue($source, $url !== '' ? $url : null);

        return [
            'id' => (int) $listing->id,
            'ats' => $ats,
            'apply_url' => $url,
            'title' => (string) ($listing->title ?? ''),
            'source' => $source,
            'form_path_hint' => $this->formPathHint($url),
            'softgarden_curated' => $this->atsHint->isSoftgardenCurated($ats),
            'usable' => $issue === null,
            'reject_reason' => $issue,
        ];
    }
}
