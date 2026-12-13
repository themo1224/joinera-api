<?php

namespace Tests\Fixtures\Match;

use App\Models\Listing;
use InvalidArgumentException;

final class HardRuleListings
{
    /**
     * @return array<string, array{category: ?string, country: ?string, education_requirement: ?string, title: string}>
     */
    private static function definitions(): array
    {
        return [
            'passAll' => [
                'category' => 'mfa',
                'country' => 'DE',
                'education_requirement' => null,
                'title' => 'Ausbildung MFA (m/w/d)',
            ],
            'industryMismatch' => [
                'category' => 'pflegefachkraft',
                'country' => 'DE',
                'education_requirement' => null,
                'title' => 'Ausbildung zur Pflegefachkraft (m/w/d)',
            ],
            'categoryUnknown' => [
                'category' => null,
                'country' => 'DE',
                'education_requirement' => null,
                // On-path title so off_path passes; blank category still OK for industry.
                'title' => 'Ausbildung MFA (m/w/d)',
            ],
            'notGermany' => [
                'category' => 'mfa',
                'country' => 'AT',
                'education_requirement' => null,
                'title' => 'Ausbildung MFA (m/w/d)',
            ],
            'requiresAbitur' => [
                'category' => 'mfa',
                'country' => 'DE',
                'education_requirement' => 'Abitur',
                'title' => 'Ausbildung MFA (m/w/d)',
            ],
            'requiresHauptschule' => [
                'category' => 'mfa',
                'country' => 'DE',
                'education_requirement' => 'Hauptschulabschluss',
                'title' => 'Ausbildung MFA (m/w/d)',
            ],
            'noEducationReq' => [
                'category' => 'mfa',
                'country' => 'DE',
                'education_requirement' => null,
                'title' => 'Ausbildung MFA (m/w/d)',
            ],
            'offPath' => [
                'category' => null,
                'country' => 'DE',
                'education_requirement' => null,
                'title' => 'Ausbildung zum Straßenbauer (m/w/d)',
            ],
        ];
    }

    public static function make(string $key): Listing
    {
        $definitions = self::definitions();

        if (! array_key_exists($key, $definitions)) {
            throw new InvalidArgumentException("Unknown hard-rule listing fixture [{$key}].");
        }

        $attrs = $definitions[$key];

        return Listing::make([
            'source' => 'fixture',
            'external_id' => 'hard-rule-'.$key,
            'fingerprint' => hash('sha256', 'fixture|hard-rule-'.$key),
            'kind' => 'job',
            'title' => $attrs['title'],
            'company' => 'Fixture GmbH',
            'city' => 'Berlin',
            'url' => 'https://jobs.joinera.test/fixture/'.$key,
            'apply_url' => 'https://karriere.fixture.test/jobs/'.$key.'/apply',
            'category' => $attrs['category'],
            'country' => $attrs['country'],
            'education_requirement' => $attrs['education_requirement'],
            'language_requirement' => null,
        ]);
    }
}
