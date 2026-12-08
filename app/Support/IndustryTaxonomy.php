<?php

namespace App\Support;

/**
 * Ausbildung industry synonym + specialization families for hard-match.
 * Keep in sync with docs/matching/Suchbegriffe_Ausbildungsgesuche.md
 * and DB industry/sub_industry slugs (IndustryCatalogSeeder + staff CRUD).
 */
final class IndustryTaxonomy
{
    /**
     * match_key => lowercase labels that belong to the family:
     * - match_key itself
     * - Beruf/search synonyms (Suchbegriffe)
     * - specialization slugs stored on profile.industry
     *
     * @var array<string, list<string>>
     */
    private const FAMILIES = [
        'pflegefachkraft' => [
            'pflegefachkraft',
            'pflegefachmann',
            'pflegefachfrau',
            'pflege',
            'gesundheits- und krankenpfleger',
            'gesundheits- und krankenpflegerin',
            'krankenpfleger',
            'krankenschwester',
            'altenpfleger',
            'altenpflegerin',
            'krankenhaus',
            'altenpflege',
            'ambulante_pflege',
        ],
        'pflegeassistent' => [
            'pflegeassistent',
            'pflegeassistentin',
            'pflegefachassistent',
            'pflegefachassistentin',
            'pflegefachhelfer',
            'pflegefachhelferin',
            'krankenpflegehelfer',
            'krankenpflegehelferin',
            'altenpflegehelfer',
            'altenpflegehelferin',
            'assistenz_krankenhaus',
            'assistenz_altenpflege',
            'assistenz_ambulant',
        ],
        'pflegehelfer' => [
            'pflegehelfer',
            'pflegehelferin',
            'pflegehilfskraft',
            'pflegehilfe',
            'pflegefachhelfer',
            'pflegefachhelferin',
            'hilfe_krankenhaus',
            'hilfe_altenpflege',
            'hilfe_ambulant',
        ],
        'mfa' => [
            'mfa',
            'medizinischer fachangestellter',
            'medizinische fachangestellte',
            'arzthelfer',
            'arzthelferin',
            'hausarztpraxis',
            'facharztpraxis',
            'klinik_mvz',
        ],
        'zfa' => [
            'zfa',
            'zahnmedizinischer fachangestellter',
            'zahnmedizinische fachangestellte',
            'zahnarzthelfer',
            'zahnarzthelferin',
            'zahnarztassistenz',
            'zahnarztpraxis',
            'kieferorthopaedie',
            'oralchirurgie',
        ],
        'gastronomie' => [
            'gastronomie',
            'gastronomiefachkraft',
            'fachkraft für gastronomie',
            'restaurantfachmann',
            'restaurantfachfrau',
            'fachmann für systemgastronomie',
            'fachfrau für systemgastronomie',
            'restaurant',
            'systemgastronomie',
            'hotel_service',
        ],
        'koch' => [
            'koch',
            'köchin',
            'restaurantkueche',
            'hotel_kantinenkueche',
            'systemkueche',
        ],
        'elektriker' => [
            'elektriker',
            'elektrikerin',
            'elektroniker',
            'elektronikerin',
            'elektroinstallateur',
            'elektroinstallateurin',
            'elektrofachkraft',
            'gebaeudetechnik',
            'automatisierungstechnik',
            'informationstechnik',
        ],
    ];

    /**
     * Ladder ranks within a domain (higher = closer to preferred Fachkraft goal).
     *
     * @var array<string, array<string, int>>
     */
    private const LADDERS = [
        'pflege' => [
            'pflegefachkraft' => 3,
            'pflegeassistent' => 2,
            'pflegehelfer' => 1,
        ],
    ];

    /**
     * Map a label to its family match_key, or return the normalized label when unknown.
     */
    public static function familyKey(?string $normalizedLower): ?string
    {
        if ($normalizedLower === null || $normalizedLower === '') {
            return null;
        }

        $known = self::knownFamilyKey($normalizedLower);

        return $known ?? $normalizedLower;
    }

    /**
     * Map a label to a known taxonomy family key, or null when unmapped.
     */
    public static function knownFamilyKey(?string $normalizedLower): ?string
    {
        if ($normalizedLower === null || $normalizedLower === '') {
            return null;
        }

        foreach (self::FAMILIES as $matchKey => $synonyms) {
            if ($normalizedLower === $matchKey || in_array($normalizedLower, $synonyms, true)) {
                return $matchKey;
            }
        }

        return null;
    }

    /**
     * Detect the best-known family whose synonym appears in free text (longest label wins).
     */
    public static function detectFamilyInText(?string $normalizedText): ?string
    {
        if ($normalizedText === null || $normalizedText === '') {
            return null;
        }

        $bestKey = null;
        $bestLen = 0;

        foreach (self::FAMILIES as $matchKey => $synonyms) {
            $labels = array_values(array_unique([$matchKey, ...$synonyms]));
            foreach ($labels as $label) {
                $label = mb_strtolower(trim($label));
                if (mb_strlen($label) < 4) {
                    continue;
                }
                if (! str_contains($normalizedText, $label)) {
                    continue;
                }
                $len = mb_strlen($label);
                if ($len > $bestLen) {
                    $bestLen = $len;
                    $bestKey = $matchKey;
                }
            }
        }

        return $bestKey;
    }

    /**
     * Infer a listing category family key from title when adapters leave category empty.
     */
    public static function inferCategoryFromTitle(?string $title): ?string
    {
        $normalized = PositionTitleMatch::normalizeLabel($title);

        return self::detectFamilyInText($normalized);
    }

    /**
     * Ladder domain for a family key (e.g. pflegefachkraft → pflege), or null.
     */
    public static function ladderDomain(?string $familyKey): ?string
    {
        if ($familyKey === null || $familyKey === '') {
            return null;
        }

        foreach (self::LADDERS as $domain => $ranks) {
            if (isset($ranks[$familyKey])) {
                return $domain;
            }
        }

        return null;
    }

    /**
     * Ladder rank within a domain (higher = more skilled). Null when not on a ladder.
     */
    public static function ladderRank(?string $familyKey): ?int
    {
        $domain = self::ladderDomain($familyKey);
        if ($domain === null || $familyKey === null) {
            return null;
        }

        return self::LADDERS[$domain][$familyKey] ?? null;
    }

    /**
     * True when two family keys are the same or share a Pflege (etc.) ladder domain.
     */
    public static function familiesCompatible(?string $left, ?string $right): bool
    {
        if ($left === null || $right === null || $left === '' || $right === '') {
            return false;
        }

        if ($left === $right) {
            return true;
        }

        $leftDomain = self::ladderDomain($left);
        $rightDomain = self::ladderDomain($right);

        return $leftDomain !== null && $leftDomain === $rightDomain;
    }

    /**
     * Lowercase labels that belong to any of the given family keys (synonyms + key).
     * Unknown family keys are included as themselves so SQL prefilters mirror familyKey().
     *
     * @param  list<string>  $familyKeys
     * @return list<string>
     */
    public static function labelsForFamilyKeys(array $familyKeys): array
    {
        $labels = [];

        foreach ($familyKeys as $familyKey) {
            if (! is_string($familyKey) || $familyKey === '') {
                continue;
            }

            if (isset(self::FAMILIES[$familyKey])) {
                foreach (self::FAMILIES[$familyKey] as $synonym) {
                    $labels[] = $synonym;
                }

                continue;
            }

            $labels[] = $familyKey;
        }

        return array_values(array_unique($labels));
    }
}
