<?php

namespace App\Support;

use App\Casts\StringListCast;

/**
 * Maps industry / sub-industry slugs to German CV display labels.
 * Keep in sync with Database\Seeders\IndustryCatalogSeeder.
 */
final class IndustryDisplayLabel
{
    /**
     * @var array<string, string>
     */
    private const LABELS_DE = [
        'pflegefachkraft' => 'Pflegefachkraft',
        'krankenhaus' => 'Krankenhaus',
        'altenpflege' => 'Altenpflege',
        'ambulante_pflege' => 'Ambulante Pflege',
        'pflegeassistent' => 'Pflegeassistenz',
        'assistenz_krankenhaus' => 'Krankenhaus',
        'assistenz_altenpflege' => 'Altenpflege',
        'assistenz_ambulant' => 'Ambulante Pflege',
        'pflegehelfer' => 'Pflegehilfe',
        'hilfe_krankenhaus' => 'Krankenhaus',
        'hilfe_altenpflege' => 'Altenpflege',
        'hilfe_ambulant' => 'Ambulante Pflege',
        'mfa' => 'MFA',
        'hausarztpraxis' => 'Hausarztpraxis',
        'facharztpraxis' => 'Facharztpraxis',
        'klinik_mvz' => 'Klinik / MVZ',
        'zfa' => 'ZFA',
        'zahnarztpraxis' => 'Zahnarztpraxis',
        'kieferorthopaedie' => 'Kieferorthopädie',
        'oralchirurgie' => 'Oralchirurgie',
        'gastronomie' => 'Gastronomie',
        'restaurant' => 'Restaurant',
        'systemgastronomie' => 'Systemgastronomie',
        'hotel_service' => 'Hotel / Service',
        'koch' => 'Koch / Köchin',
        'restaurantkueche' => 'Restaurantküche',
        'hotel_kantinenkueche' => 'Hotel / Kantine',
        'systemkueche' => 'Systemgastronomie',
        'elektriker' => 'Elektronik / Elektro',
        'gebaeudetechnik' => 'Energie- und Gebäudetechnik',
        'automatisierungstechnik' => 'Automatisierungs- und Systemtechnik',
        'informationstechnik' => 'Informations- und Telekommunikationstechnik',
    ];

    public static function forSlug(string $slug): string
    {
        $key = strtolower(trim($slug));
        if ($key === '') {
            return '';
        }

        if (isset(self::LABELS_DE[$key])) {
            return self::LABELS_DE[$key];
        }

        // Never print raw snake_case on a CV.
        if (str_contains($key, '_')) {
            $words = preg_split('/_+/', $key) ?: [];
            $titled = array_map(
                static fn (string $w): string => $w === '' ? '' : mb_strtoupper(mb_substr($w, 0, 1)).mb_substr($w, 1),
                $words,
            );

            return trim(implode(' ', $titled));
        }

        return $slug;
    }

    /**
     * @param  list<string>|mixed  $raw
     * @return list<string>
     */
    public static function labelsForList(mixed $raw): array
    {
        $out = [];
        $seen = [];
        foreach (StringListCast::normalize($raw) as $item) {
            $label = self::forSlug($item);
            if ($label === '') {
                continue;
            }
            $dedupeKey = mb_strtolower($label);
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;
            $out[] = $label;
        }

        return $out;
    }

    public static function join(mixed $raw): string
    {
        return implode(', ', self::labelsForList($raw));
    }
}
