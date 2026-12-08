<?php

namespace App\Services;

use App\Enums\MatchHardSkipReason;
use App\Enums\MatchStatus;
use App\Models\CandidateListingMatch;
use App\Support\IndustryTaxonomy;
use App\Support\PositionTitleMatch;
use Illuminate\Support\Collection;

/**
 * Keep one proposed row per employer + title/program family; skip near-duplicates.
 */
class DeduplicateProposedMatches
{
    public function handle(int $userId): int
    {
        /** @var Collection<int, CandidateListingMatch> $matches */
        $matches = CandidateListingMatch::query()
            ->where('user_id', $userId)
            ->where('status', MatchStatus::Proposed)
            ->with('listing')
            ->orderByDesc('rank_score')
            ->orderByDesc('id')
            ->get();

        if ($matches->count() < 2) {
            return 0;
        }

        $keptKeys = [];
        $skipped = 0;

        foreach ($matches as $match) {
            $listing = $match->listing;
            if ($listing === null) {
                continue;
            }

            $key = $this->programKey(
                is_string($listing->company) ? $listing->company : '',
                is_string($listing->title) ? $listing->title : '',
                is_string($listing->category) ? $listing->category : null,
            );

            if ($key === null) {
                continue;
            }

            if (! isset($keptKeys[$key])) {
                $keptKeys[$key] = $match->id;

                continue;
            }

            $match->status = MatchStatus::Skipped;
            $match->hard_skip_reason = MatchHardSkipReason::DuplicateProgram;
            $match->queued_at = null;
            $match->save();
            $skipped++;
        }

        return $skipped;
    }

    private function programKey(string $company, string $title, ?string $category): ?string
    {
        $companyNorm = PositionTitleMatch::normalizeLabel($company);
        if ($companyNorm === null) {
            return null;
        }

        $titleNorm = PositionTitleMatch::normalizeLabel($title) ?? '';
        $family = IndustryTaxonomy::knownFamilyKey(
            $category !== null ? mb_strtolower(trim($category)) : null,
        ) ?? IndustryTaxonomy::detectFamilyInText($titleNorm);

        if ($family !== null) {
            return $companyNorm.'|'.$family;
        }

        // Fallback: collapse near-identical titles for the same employer.
        $compactTitle = preg_replace('/\b(m\/w\/d|w\/m\/d|ausbildung|zum|zur|als)\b/u', '', $titleNorm) ?? $titleNorm;
        $compactTitle = trim(preg_replace('/\s+/u', ' ', $compactTitle) ?? $compactTitle);
        if ($compactTitle === '') {
            return null;
        }

        return $companyNorm.'|title:'.$compactTitle;
    }
}
