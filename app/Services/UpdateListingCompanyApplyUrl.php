<?php

namespace App\Services;

use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Models\CandidateListingMatch;
use App\Models\Listing;
use App\Support\ApplyUrlPreference;
use Illuminate\Support\Facades\DB;

/**
 * Staff handoff: paste a real company apply URL onto a listing, then reopen URL-gated skips.
 */
class UpdateListingCompanyApplyUrl
{
    /**
     * @return array{
     *     ok: true,
     *     listing: Listing,
     *     rematched: int
     * }|array{ok: false, code: string}
     */
    public function handle(Listing $listing, string $applyUrl): array
    {
        $normalized = ApplyUrlPreference::normalizeHttpUrl(trim($applyUrl));
        if ($normalized === null) {
            return ['ok' => false, 'code' => 'invalid_apply_url'];
        }

        $issue = ApplyUrlPreference::companyApplyUrlIssue((string) $listing->source, $normalized);
        if ($issue !== null) {
            return ['ok' => false, 'code' => $issue];
        }

        $rematched = 0;

        DB::transaction(function () use ($listing, $normalized, &$rematched): void {
            $listing->apply_url = $normalized;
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
            'ok' => true,
            'listing' => $listing->fresh(),
            'rematched' => $rematched,
        ];
    }
}
