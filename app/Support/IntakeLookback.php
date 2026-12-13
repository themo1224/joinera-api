<?php

namespace App\Support;

use Carbon\Carbon;
use Throwable;

/**
 * Intake crawl window: include still-open listings posted within lookback_days.
 * Missing/unparseable posted_at stays eligible (boards often omit list dates).
 */
final class IntakeLookback
{
    public static function days(): int
    {
        return max(1, (int) config('joinera.sites.intake_lookback_days', 60));
    }

    public static function cutoff(): Carbon
    {
        return now()->subDays(self::days())->startOfDay();
    }

    public static function isWithinLookback(mixed $postedAt): bool
    {
        if ($postedAt === null || $postedAt === '') {
            return true;
        }

        if (! is_string($postedAt) && ! $postedAt instanceof Carbon) {
            return true;
        }

        try {
            $parsed = $postedAt instanceof Carbon
                ? $postedAt
                : Carbon::parse($postedAt);

            return $parsed->gte(self::cutoff());
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Newest-first crawl stop: every dated item on the page is older than lookback.
     * Undated-only pages never trigger a lookback stop.
     *
     * @param  list<mixed>  $postedAts
     */
    public static function pageIsPastLookback(array $postedAts): bool
    {
        $cutoff = self::cutoff();
        $sawDated = false;

        foreach ($postedAts as $postedAt) {
            if ($postedAt === null || $postedAt === '') {
                continue;
            }

            if (! is_string($postedAt) && ! $postedAt instanceof Carbon) {
                continue;
            }

            try {
                $parsed = $postedAt instanceof Carbon
                    ? $postedAt
                    : Carbon::parse($postedAt);
            } catch (Throwable) {
                continue;
            }

            $sawDated = true;

            if ($parsed->gte($cutoff)) {
                return false;
            }
        }

        return $sawDated;
    }
}
