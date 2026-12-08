<?php

namespace App\Support;

/**
 * Preferred-occupation vs listing title with taxonomy ladder awareness.
 *
 * Goal occupations (e.g. Pflegefachkraft) outrank adjacent ladder roles
 * (Assistent / Helfer) so soft scoring can hide near-misses by default.
 *
 * @phpstan-type Quality 'strong'|'partial'|'adjacent'|'none'
 */
final class OccupationGoalMatch
{
    /**
     * @return array{
     *     quality: Quality|null,
     *     preferred_family: ?string,
     *     title_family: ?string,
     *     reason: string|null,
     *     summary: string|null
     * }
     */
    public static function evaluate(?string $preferredOccupation, ?string $listingTitle): array
    {
        $occupation = PositionTitleMatch::normalizeLabel($preferredOccupation);
        if ($occupation === null) {
            return [
                'quality' => null,
                'preferred_family' => null,
                'title_family' => null,
                'reason' => null,
                'summary' => null,
            ];
        }

        $title = PositionTitleMatch::normalizeLabel($listingTitle) ?? '';
        $preferredFamily = IndustryTaxonomy::knownFamilyKey($occupation)
            ?? IndustryTaxonomy::detectFamilyInText($occupation);
        $titleFamily = IndustryTaxonomy::detectFamilyInText($title);

        $tokenQuality = PositionTitleMatch::qualityNormalized($occupation, $title);

        if ($tokenQuality === 'strong') {
            return self::result('strong', $preferredFamily, $titleFamily, 'title_strong_match', 'Exact or near-exact preferred occupation title');
        }

        if (
            $preferredFamily !== null
            && $titleFamily !== null
            && $preferredFamily === $titleFamily
        ) {
            return self::result('strong', $preferredFamily, $titleFamily, 'occupation_family_match', 'Same occupation family as preferred goal');
        }

        if (
            $preferredFamily !== null
            && $titleFamily !== null
            && IndustryTaxonomy::familiesCompatible($preferredFamily, $titleFamily)
        ) {
            $preferredRank = IndustryTaxonomy::ladderRank($preferredFamily);
            $titleRank = IndustryTaxonomy::ladderRank($titleFamily);
            if ($preferredRank !== null && $titleRank !== null && $titleRank < $preferredRank) {
                return self::result(
                    'adjacent',
                    $preferredFamily,
                    $titleFamily,
                    'adjacent_ladder_below_goal',
                    'Adjacent lower ladder role (below preferred occupation)',
                );
            }
            if ($preferredRank !== null && $titleRank !== null && $titleRank > $preferredRank) {
                return self::result(
                    'partial',
                    $preferredFamily,
                    $titleFamily,
                    'adjacent_ladder_above_goal',
                    'Related higher ladder role in the same occupation domain',
                );
            }
        }

        if (
            $tokenQuality === 'partial'
            && (
                $titleFamily === null
                || $preferredFamily === null
                || IndustryTaxonomy::familiesCompatible($preferredFamily, $titleFamily)
            )
        ) {
            return self::result('partial', $preferredFamily, $titleFamily, 'title_partial_match', 'Partial title overlap with preferred occupation');
        }

        if ($titleFamily !== null && $preferredFamily !== null && IndustryTaxonomy::familiesCompatible($preferredFamily, $titleFamily)) {
            return self::result(
                'adjacent',
                $preferredFamily,
                $titleFamily,
                'adjacent_ladder_below_goal',
                'Adjacent ladder role in preferred occupation domain',
            );
        }

        // Taxonomy title family that is unrelated to the preferred goal → hard none.
        if (
            $titleFamily !== null
            && $preferredFamily !== null
            && ! IndustryTaxonomy::familiesCompatible($preferredFamily, $titleFamily)
        ) {
            return self::result('none', $preferredFamily, $titleFamily, 'title_no_overlap', 'Title occupation family unrelated to preferred goal');
        }

        return self::result('none', $preferredFamily, $titleFamily, 'title_no_overlap', 'Title does not match preferred occupation');
    }

    /**
     * @param  Quality  $quality
     * @return array{
     *     quality: Quality,
     *     preferred_family: ?string,
     *     title_family: ?string,
     *     reason: string,
     *     summary: string
     * }
     */
    private static function result(
        string $quality,
        ?string $preferredFamily,
        ?string $titleFamily,
        string $reason,
        string $summary,
    ): array {
        return [
            'quality' => $quality,
            'preferred_family' => $preferredFamily,
            'title_family' => $titleFamily,
            'reason' => $reason,
            'summary' => $summary,
        ];
    }
}
