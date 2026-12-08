<?php

namespace Tests\Fixtures\Match;

use App\Models\Listing;
use InvalidArgumentException;

final class SoftRuleListings
{
    /**
     * @return array<string, array{title: string, category: ?string, preferred_hint?: string}>
     */
    private static function definitions(): array
    {
        return [
            'titleFullStack' => [
                'title' => 'Full-Stack Entwickler (m/w/d)',
                'category' => 'IT',
            ],
            'titlePflegefachkraft' => [
                'title' => 'Ausbildung zur Pflegefachkraft',
                'category' => 'pflegefachkraft',
            ],
            'titlePflegehelfer' => [
                'title' => 'Pflegehelfer (m/w/d) in der Altenpflege',
                'category' => 'pflegehelfer',
            ],
            'titleUnrelated' => [
                'title' => 'Koch (m/w/d) in der Systemküche',
                'category' => 'IT',
            ],
            'titleElektriker' => [
                'title' => 'Elektroniker für Automatisierungstechnik',
                'category' => 'elektriker',
            ],
            'noCategory' => [
                'title' => 'Full-Stack Entwickler',
                'category' => null,
            ],
        ];
    }

    public static function make(string $key): Listing
    {
        $definitions = self::definitions();

        if (! array_key_exists($key, $definitions)) {
            throw new InvalidArgumentException("Unknown soft-rule listing fixture [{$key}].");
        }

        $attrs = $definitions[$key];

        return Listing::make([
            'source' => 'fixture',
            'external_id' => 'soft-rule-'.$key,
            'fingerprint' => hash('sha256', 'fixture|soft-rule-'.$key),
            'kind' => 'job',
            'title' => $attrs['title'],
            'company' => 'Fixture GmbH',
            'city' => 'Berlin',
            'url' => 'https://jobs.joinera.test/fixture/soft/'.$key,
            'category' => $attrs['category'],
            'country' => 'DE',
            'education_requirement' => null,
            'language_requirement' => 'de C1',
        ]);
    }
}
