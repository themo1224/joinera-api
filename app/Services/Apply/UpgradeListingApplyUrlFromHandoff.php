<?php

namespace App\Services\Apply;

use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Models\Application;
use App\Models\CandidateListingMatch;
use App\Models\Listing;
use App\Support\ApplyUrlPreference;
use App\Support\AtsHintFromUrl;
use Illuminate\Support\Facades\DB;

/**
 * Phase 3 — fail-closed listing apply_url upgrade when Mode B discovers a stronger ATS handoff URL.
 */
final class UpgradeListingApplyUrlFromHandoff
{
    /**
     * @param  array<string, mixed>|null  $formPlan
     * @return array{upgraded: bool, apply_url?: string|null, code?: string|null}
     */
    public function handle(Application $application, ?array $formPlan): array
    {
        if ($formPlan === null || $formPlan === []) {
            return ['upgraded' => false, 'code' => 'no_form_plan'];
        }

        $handoff = isset($formPlan['apply_handoff_url']) && is_string($formPlan['apply_handoff_url'])
            ? trim($formPlan['apply_handoff_url'])
            : '';
        if ($handoff === '') {
            return ['upgraded' => false, 'code' => 'no_handoff'];
        }

        $listing = $application->listing;
        if (! $listing instanceof Listing) {
            $listing = Listing::query()->find($application->listing_id);
        }
        if (! $listing instanceof Listing) {
            return ['upgraded' => false, 'code' => 'no_listing'];
        }

        $source = (string) $listing->source;
        $issue = ApplyUrlPreference::companyApplyUrlIssue($source, $handoff);
        if ($issue !== null) {
            return ['upgraded' => false, 'code' => $issue];
        }

        $normalizedHandoff = ApplyUrlPreference::normalizeHttpUrl($handoff);
        if ($normalizedHandoff === null) {
            return ['upgraded' => false, 'code' => 'invalid_apply_url'];
        }

        $existing = is_string($listing->apply_url) ? $listing->apply_url : null;
        $existingNorm = ApplyUrlPreference::normalizeHttpUrl($existing);

        if ($existingNorm !== null && strcasecmp($existingNorm, $normalizedHandoff) === 0) {
            return ['upgraded' => false, 'code' => 'unchanged'];
        }

        $shouldUpgrade = ApplyUrlPreference::shouldUpgradeApplyUrl($source, $existing, $normalizedHandoff);
        if (! $shouldUpgrade) {
            // ATS deep link may beat an already-"usable" marketing career URL.
            $handoffAts = (new AtsHintFromUrl)->infer($normalizedHandoff);
            $existingAts = (new AtsHintFromUrl)->infer($existingNorm);
            if ($handoffAts === AtsHintFromUrl::BUCKET_OTHER) {
                return ['upgraded' => false, 'code' => 'not_stronger'];
            }
            if ($existingAts !== AtsHintFromUrl::BUCKET_OTHER && $existingAts === $handoffAts) {
                return ['upgraded' => false, 'code' => 'not_stronger'];
            }
            if ($existingAts !== AtsHintFromUrl::BUCKET_OTHER) {
                return ['upgraded' => false, 'code' => 'not_stronger'];
            }
        }

        $preferred = ApplyUrlPreference::preferStrongCompanyApplyUrl(
            $source,
            $normalizedHandoff,
            $existing,
        );
        if ($preferred === null || strcasecmp($preferred, $normalizedHandoff) !== 0) {
            return ['upgraded' => false, 'code' => 'preference_reject'];
        }

        $rematched = 0;
        DB::transaction(function () use ($listing, $normalizedHandoff, &$rematched): void {
            $listing->apply_url = $normalizedHandoff;
            $listing->apply_url_fixed_at = now();
            $listing->save();

            $matches = CandidateListingMatch::query()
                ->where('listing_id', $listing->id)
                ->where('status', MatchStatus::Skipped)
                ->whereIn('hard_skip_reason', [
                    MatchHardSkipReason::MissingCompanyApplyUrl,
                ])
                ->get();

            foreach ($matches as $match) {
                $match->status = MatchStatus::Proposed;
                $match->hard_skip_reason = null;
                $match->save();
                $rematched++;
            }
        });

        return [
            'upgraded' => true,
            'apply_url' => $normalizedHandoff,
            'code' => $rematched > 0 ? 'upgraded_rematched' : 'upgraded',
        ];
    }
}
