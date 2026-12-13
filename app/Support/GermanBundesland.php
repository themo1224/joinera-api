<?php

namespace App\Support;

/**
 * German Bundesländer (ISO 3166-2:DE style codes) and PLZ → code lookup.
 */
final class GermanBundesland
{
    /** @var list<string> */
    public const CODES = [
        'BW',
        'BY',
        'BE',
        'BB',
        'HB',
        'HH',
        'HE',
        'MV',
        'NI',
        'NW',
        'RP',
        'SL',
        'SN',
        'ST',
        'SH',
        'TH',
    ];

    /**
     * Inclusive PLZ ranges → Bundesland code (approximate; gaps return null).
     *
     * @var list<array{0: int, 1: int, 2: string}>
     */
    private const PLZ_RANGES = [
        [1000, 2999, 'SN'],
        [3000, 3255, 'BB'],
        [4000, 4889, 'SN'],
        [6108, 6928, 'ST'],
        [7318, 7989, 'TH'],
        [8056, 9669, 'SN'],
        [10115, 14199, 'BE'],
        [14461, 16949, 'BB'],
        [17033, 19417, 'MV'],
        [20095, 22769, 'HH'],
        [22801, 25999, 'SH'],
        [26001, 27499, 'NI'],
        [27568, 27580, 'HB'],
        [27607, 27809, 'NI'],
        [28001, 28779, 'HB'],
        [28790, 29399, 'NI'],
        [29410, 29416, 'ST'],
        [29439, 31868, 'NI'],
        [32001, 33829, 'NW'],
        [34117, 37299, 'HE'],
        [37308, 37359, 'TH'],
        [37412, 37649, 'NI'],
        [37671, 37697, 'NW'],
        [38000, 38559, 'NI'],
        [38600, 38729, 'ST'],
        [38820, 39649, 'ST'],
        [40210, 47929, 'NW'],
        [48143, 48739, 'NW'],
        [49074, 49849, 'NI'],
        [50126, 53949, 'NW'],
        [54150, 56869, 'RP'],
        [57001, 57589, 'RP'],
        [57610, 57648, 'RP'],
        [58001, 59969, 'NW'],
        [60306, 63699, 'HE'],
        [63739, 63933, 'BY'],
        [64283, 65936, 'HE'],
        [66111, 66839, 'SL'],
        [66849, 67829, 'RP'],
        [68159, 68549, 'BW'],
        [68623, 68649, 'HE'],
        [68723, 69469, 'BW'],
        [69483, 69518, 'HE'],
        [70000, 79879, 'BW'],
        [80331, 89438, 'BY'],
        [90000, 96489, 'BY'],
        [96515, 96529, 'TH'],
        [97000, 97909, 'BY'],
        [98527, 99998, 'TH'],
    ];

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return self::CODES;
    }

    public static function isValidCode(string $code): bool
    {
        return in_array(strtoupper(trim($code)), self::CODES, true);
    }

    /**
     * @param  list<mixed>  $raw
     * @return list<string>
     */
    public static function normalizeList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $item) {
            if (! is_string($item) && ! is_numeric($item)) {
                continue;
            }
            $code = strtoupper(trim((string) $item));
            if ($code === '' || ! in_array($code, self::CODES, true)) {
                continue;
            }
            if (! in_array($code, $out, true)) {
                $out[] = $code;
            }
        }

        return $out;
    }

    public static function codeFromPlz(?string $plz): ?string
    {
        if ($plz === null) {
            return null;
        }

        $digits = preg_replace('/\D+/u', '', $plz) ?? '';
        if (strlen($digits) !== 5) {
            return null;
        }

        $n = (int) $digits;
        if ($n < 1000 || $n > 99999) {
            return null;
        }

        foreach (self::PLZ_RANGES as [$from, $to, $code]) {
            if ($n >= $from && $n <= $to) {
                return $code;
            }
        }

        return null;
    }

    /**
     * Empty preferred list means all provinces allowed.
     * Unknown listing province means allowed (do not hard-skip).
     *
     * @param  list<string>  $preferredCodes
     */
    public static function isAllowed(array $preferredCodes, ?string $listingProvinceCode): bool
    {
        $preferred = self::normalizeList($preferredCodes);
        if ($preferred === []) {
            return true;
        }

        if ($listingProvinceCode === null || $listingProvinceCode === '') {
            return true;
        }

        $listing = strtoupper(trim($listingProvinceCode));

        return in_array($listing, $preferred, true);
    }
}
