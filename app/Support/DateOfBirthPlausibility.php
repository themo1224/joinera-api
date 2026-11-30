<?php

namespace App\Support;

use Carbon\Carbon;
use DateTimeInterface;

final class DateOfBirthPlausibility
{
    public const MIN_AGE = 14;

    public const MAX_AGE = 100;

    /**
     * @return null|string Null when acceptable; otherwise a machine code:
     *                     invalid | future | too_young | too_old
     */
    public static function evaluate(?string $isoDate, ?DateTimeInterface $now = null): ?string
    {
        if ($isoDate === null) {
            return null;
        }

        $trimmed = trim($isoDate);
        if ($trimmed === '') {
            return null;
        }

        try {
            $dob = Carbon::parse($trimmed)->startOfDay();
        } catch (\Throwable) {
            return 'invalid';
        }

        $today = Carbon::instance($now ?? now())->startOfDay();

        if ($dob->greaterThan($today)) {
            return 'future';
        }

        $age = $dob->diffInYears($today);

        if ($age < self::MIN_AGE) {
            return 'too_young';
        }

        if ($age > self::MAX_AGE) {
            return 'too_old';
        }

        return null;
    }

    public static function messageFor(?string $code): string
    {
        return match ($code) {
            'future' => 'Date of birth cannot be in the future.',
            'too_young' => 'Date of birth implies an age under '.self::MIN_AGE.'.',
            'too_old' => 'Date of birth implies an age over '.self::MAX_AGE.'.',
            'invalid' => 'Date of birth is not a valid date.',
            default => 'Date of birth is not plausible.',
        };
    }
}
