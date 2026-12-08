<?php

namespace App\Support;

class EducationRequirement
{
    /**
     * Ordered DE education ranks (higher index = higher qualification).
     *
     * @var array<string, int>
     */
    private const RANKS = [
        'hauptschulabschluss' => 1,
        'mittlere reife' => 2,
        'realschulabschluss' => 2,
        'abitur' => 3,
        'fachhochschulreife' => 3,
        'bachelor' => 4,
        'master' => 5,
    ];

    /**
     * Synonyms mapped onto canonical ladder keys before ranking (exact match).
     *
     * @var array<string, string>
     */
    private const ALIASES = [
        'fachabitur' => 'fachhochschulreife',
        'baccalauréat' => 'abitur',
        'baccalaureat' => 'abitur',
        'bac' => 'abitur',
        'reifezeugnis' => 'abitur',
        'licence' => 'bachelor',
        'diplome d\'etudes universitaires generales' => 'bachelor',
        'diplôme d\'études universitaires générales' => 'bachelor',
        'deug' => 'bachelor',
        'hochschulabschluss' => 'bachelor',
        'university' => 'bachelor',
        'universitaet' => 'bachelor',
        'universität' => 'bachelor',
        'high school diploma' => 'abitur',
        'iranian high school diploma' => 'abitur',
        'pre-university' => 'abitur',
        'pre-university course' => 'abitur',
        'voruniversitätslehrgang' => 'abitur',
        'voruniversitaetslehrgang' => 'abitur',
        'abitur-equivalent' => 'abitur',
        'abitur equivalent' => 'abitur',
    ];

    /**
     * Phrases detected inside free-text education summaries (longest first).
     * Short exact-only aliases like "bac" are intentionally omitted here.
     *
     * @var array<string, string>
     */
    private const CONTAINED_ALIASES = [
        'diplôme d\'études universitaires générales' => 'bachelor',
        'diplome d\'etudes universitaires generales' => 'bachelor',
        'iranian high school diploma' => 'abitur',
        'high school diploma' => 'abitur',
        'pre-university course' => 'abitur',
        'pre-university' => 'abitur',
        'voruniversitätslehrgang' => 'abitur',
        'voruniversitaetslehrgang' => 'abitur',
        'abitur-equivalent' => 'abitur',
        'abitur equivalent' => 'abitur',
        'hochschulabschluss' => 'bachelor',
        'fachhochschulreife' => 'fachhochschulreife',
        'realschulabschluss' => 'realschulabschluss',
        'hauptschulabschluss' => 'hauptschulabschluss',
        'mittlere reife' => 'mittlere reife',
        'reifezeugnis' => 'abitur',
        'fachabitur' => 'fachhochschulreife',
        'baccalauréat' => 'abitur',
        'baccalaureat' => 'abitur',
        'bachelor' => 'bachelor',
        'master' => 'master',
        'abitur' => 'abitur',
        'licence' => 'bachelor',
        'university' => 'bachelor',
        'universität' => 'bachelor',
        'universitaet' => 'bachelor',
    ];

    /**
     * Listing values that mean no real education bar (same as null requirement).
     *
     * @var list<string>
     */
    private const OPEN_REQUIREMENTS = [
        'beliebig',
        'keine angabe',
        'ohne angabe',
        'ohne schulabschluss',
        'nicht erforderlich',
        'kein schulabschluss',
    ];

    public function satisfies(?string $candidateEducation, ?string $requirement): bool
    {
        $required = $this->normalize($requirement);

        if ($required === null || $this->isOpenRequirement($required)) {
            return true;
        }

        $requiredRank = $this->rank($requirement);
        $candidateRank = $this->rank($candidateEducation);

        if ($requiredRank !== null && $candidateRank !== null) {
            return $candidateRank >= $requiredRank;
        }

        $candidate = $this->normalize($candidateEducation);

        if ($candidate === null) {
            return false;
        }

        return $candidate === $required;
    }

    /**
     * Rank for ordered comparison (1–5). Null when the value is unknown.
     */
    public function rank(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        $normalized = $this->normalize($trimmed);
        if ($normalized !== null && isset(self::RANKS[$normalized])) {
            return self::RANKS[$normalized];
        }

        $haystack = mb_strtolower($trimmed);
        $best = null;

        foreach (self::CONTAINED_ALIASES as $phrase => $canonical) {
            if (! str_contains($haystack, $phrase)) {
                continue;
            }
            $rank = self::RANKS[$canonical] ?? null;
            if ($rank !== null && ($best === null || $rank > $best)) {
                $best = $rank;
            }
        }

        foreach (self::RANKS as $key => $rank) {
            if (! str_contains($haystack, $key)) {
                continue;
            }
            if ($best === null || $rank > $best) {
                $best = $rank;
            }
        }

        return $best;
    }

    public function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        $normalized = mb_strtolower($trimmed);

        return self::ALIASES[$normalized] ?? $normalized;
    }

    private function isOpenRequirement(string $normalizedRequirement): bool
    {
        return in_array($normalizedRequirement, self::OPEN_REQUIREMENTS, true);
    }
}
