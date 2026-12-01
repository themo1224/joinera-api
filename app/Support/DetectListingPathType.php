<?php

namespace App\Support;

use App\Enums\ListingKind;
use App\Models\Listing;

/**
 * Derive apprenticeship / dual study / job from listing kind + title heuristics.
 * Dual programs often arrive as kind=ausbildung with "Duales Studium" in the title.
 */
final class DetectListingPathType
{
    public const AUSBILDUNG = 'ausbildung';

    public const DUAL_STUDY = 'dual_study';

    public const JOB = 'job';

    /** @var list<string> */
    public const ALL = [self::AUSBILDUNG, self::DUAL_STUDY, self::JOB];

    public function handle(Listing $listing): string
    {
        $kind = $listing->kind instanceof ListingKind
            ? $listing->kind
            : ListingKind::tryFrom((string) $listing->kind);

        if ($kind === ListingKind::Job) {
            return self::JOB;
        }

        if ($this->looksDualStudy((string) ($listing->title ?? ''))) {
            return self::DUAL_STUDY;
        }

        return self::AUSBILDUNG;
    }

    public function looksDualStudy(string $title): bool
    {
        $normalized = mb_strtolower(trim($title));
        if ($normalized === '') {
            return false;
        }

        $patterns = [
            'duales studium',
            'duales bachelor',
            'duales master',
            'dual bachelor',
            'dual master',
            'dual studium',
            'dualestudium',
            'dualer bachelor',
            'dualer master',
            'dualstudiengang',
            'duales ausbildungsstudium',
        ];

        foreach ($patterns as $pattern) {
            if (str_contains($normalized, $pattern)) {
                return true;
            }
        }

        // "dual" near bachelor/master/studium without matching plain Ausbildung duale Ausbildung phrases loosely.
        if (preg_match('/\bdual(?:es|er|e)?\b.{0,24}\b(bachelor|master|studium|studiengang)\b/u', $normalized) === 1) {
            return true;
        }

        return false;
    }
}
