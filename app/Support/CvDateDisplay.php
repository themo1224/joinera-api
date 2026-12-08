<?php

namespace App\Support;

/**
 * Formats profile date strings for German CV display.
 */
final class CvDateDisplay
{
    public static function format(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $lower = mb_strtolower($trimmed);
        if (in_array($lower, ['heute', 'present', 'current', 'jetzt'], true)) {
            return 'heute';
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $trimmed, $m) === 1) {
            return $m[2].'.'.$m[1];
        }
        if (preg_match('/^(\d{4})-(\d{2})$/', $trimmed, $m) === 1) {
            return $m[2].'.'.$m[1];
        }
        if (preg_match('/^(\d{4})$/', $trimmed) === 1) {
            return $trimmed;
        }

        return $trimmed;
    }

    public static function range(?string $start, ?string $end, string $separator = ' – '): ?string
    {
        $s = self::format($start);
        $e = self::format($end);
        if ($s === null && $e === null) {
            return null;
        }
        if ($s !== null && $e !== null) {
            return $s.$separator.$e;
        }

        return $s ?? $e;
    }
}
