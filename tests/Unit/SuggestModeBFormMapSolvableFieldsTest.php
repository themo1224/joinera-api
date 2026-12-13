<?php

namespace Tests\Unit;

use App\Services\Apply\SuggestModeBFormMap;
use Mockery;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class SuggestModeBFormMapSolvableFieldsTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_force_skip_captcha_country_and_adult_guardian(): void
    {
        $service = new SuggestModeBFormMap(Mockery::mock(\App\Contracts\LlmClient::class));
        $method = new ReflectionMethod(SuggestModeBFormMap::class, 'forceSkipSolvableStaffFields');
        $method->setAccessible(true);

        $fields = [
            [
                'id' => 'captcha',
                'label' => 'Bitte die abgebildeten Zeichen eingeben, um Datenmissbrauch zu vermeiden:*',
                'name' => 'captcha',
                'type' => 'text',
                'required' => true,
            ],
            [
                'id' => 'countryIsoA2',
                'label' => 'Land, Deutschland',
                'name' => 'countryIsoA2',
                'type' => 'select',
                'required' => true,
                'options' => ['Bitte wählen', 'Deutschland', 'Österreich'],
            ],
            [
                'id' => 'guardian',
                'label' => 'Einwilligung der Erziehungsberechtigten:*',
                'name' => 'consentOfLegalGuardiansAttachmentFile',
                'type' => 'file',
                'required' => true,
            ],
        ];

        $validated = [
            [
                'field_id' => 'captcha',
                'action' => 'staff',
                'value' => null,
                'confidence' => 0.5,
                'source_key' => null,
                'reason' => 'unsure',
            ],
            [
                'field_id' => 'countryIsoA2',
                'action' => 'staff',
                'value' => null,
                'confidence' => 0.5,
                'source_key' => null,
                'reason' => 'unsure',
            ],
            [
                'field_id' => 'guardian',
                'action' => 'staff',
                'value' => null,
                'confidence' => 0.5,
                'source_key' => null,
                'reason' => 'unsure',
            ],
        ];

        $out = $method->invoke($service, $validated, $fields, [
            'date_of_birth' => '1998-05-12',
        ]);

        $byId = [];
        foreach ($out as $row) {
            $byId[$row['field_id']] = $row;
        }

        $this->assertSame('skip', $byId['captcha']['action']);
        $this->assertSame('map', $byId['countryIsoA2']['action']);
        $this->assertSame('Deutschland', $byId['countryIsoA2']['value']);
        $this->assertSame('skip', $byId['guardian']['action']);
        $this->assertSame('age_gate_adult', $byId['guardian']['source_key']);
    }
}
