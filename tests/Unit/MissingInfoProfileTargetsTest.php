<?php

namespace Tests\Unit;

use App\Support\MissingInfoProfileTargets;
use PHPUnit\Framework\TestCase;

class MissingInfoProfileTargetsTest extends TestCase
{
    public function test_labels_from_stop_reason(): void
    {
        $this->assertSame(
            ['Telefon', 'PLZ'],
            MissingInfoProfileTargets::labelsFromStopReason('missing_info:Telefon|PLZ'),
        );
        $this->assertSame([], MissingInfoProfileTargets::labelsFromStopReason('captcha'));
    }

    public function test_humanizes_machine_and_opaque_labels(): void
    {
        $this->assertSame('Required dropdown', MissingInfoProfileTargets::humanizeLabel('empty_required_select'));
        $this->assertSame('Required field', MissingInfoProfileTargets::humanizeLabel('ui-id-230'));
        $this->assertSame(
            'Sicherheitsabfrage (Captcha)',
            MissingInfoProfileTargets::humanizeLabel('powermail_field_sicherheitsabfragebitteergebnisseintragen'),
        );
        $this->assertSame(
            ['Required dropdown'],
            MissingInfoProfileTargets::labelsFromStopReason('missing_info:empty_required_select'),
        );
        $this->assertSame(
            ['Required field'],
            MissingInfoProfileTargets::labelsFromStopReason('missing_info:ui-id-230|ui-id-235'),
        );
    }

    public function test_phone_and_unknown_targets(): void
    {
        $this->assertSame(['phone'], MissingInfoProfileTargets::forLabel('Telefon'));
        $this->assertSame(
            ['phone'],
            MissingInfoProfileTargets::forLabel('Handynummer inkl. Länderkennung (z.B. +49) *'),
        );
        $this->assertSame(['postal_code'], MissingInfoProfileTargets::forLabel('Postleitzahl *'));
        $this->assertSame(['residence_city'], MissingInfoProfileTargets::forLabel('Ort *'));
        $this->assertSame(
            ['street', 'house_number'],
            MissingInfoProfileTargets::forLabel('Straße und Hausnummer *'),
        );
        $this->assertSame(['about'], MissingInfoProfileTargets::forLabel('Interessen'));
        $this->assertSame(['about'], MissingInfoProfileTargets::forLabel('Stärken'));
        $this->assertSame(['about'], MissingInfoProfileTargets::forLabel('Hobbies'));
        $this->assertSame(['about'], MissingInfoProfileTargets::forLabel('Nachricht*'));
        $this->assertSame(['about'], MissingInfoProfileTargets::forLabel('Mitteilung'));
        $this->assertSame(['preferred_occupation'], MissingInfoProfileTargets::forLabel('Wunschberuf'));
        $this->assertSame(['phone'], MissingInfoProfileTargets::forLabel('Mobil'));
        $this->assertSame(['about'], MissingInfoProfileTargets::forLabel('Betreff*'));
        $this->assertSame(['work_residence_note'], MissingInfoProfileTargets::forLabel('Staatsangehörigkeit'));
        $this->assertSame([], MissingInfoProfileTargets::forLabel('antworten[298]'));
        $this->assertTrue(MissingInfoProfileTargets::isCredentialLabel('username'));
        $this->assertTrue(MissingInfoProfileTargets::isCredentialLabel('password'));
        $this->assertTrue(MissingInfoProfileTargets::isCredentialLabel('Benutzername'));
        $this->assertFalse(MissingInfoProfileTargets::isCredentialLabel('Telefon'));
        $this->assertSame([], MissingInfoProfileTargets::forLabel('username'));
        $this->assertSame([], MissingInfoProfileTargets::forLabel('password'));
    }

    public function test_live_stop_labels_split_mapped_and_unmapped(): void
    {
        $labels = MissingInfoProfileTargets::labelsFromStopReason(
            'missing_info:Mobil|Betreff*|antworten[298]',
        );
        $this->assertSame(['Mobil', 'Betreff*', 'antworten[298]'], $labels);
        $this->assertSame(['phone', 'about'], MissingInfoProfileTargets::targetsFor($labels));
        $this->assertSame(['antworten[298]'], MissingInfoProfileTargets::unmappedLabels($labels));
    }

    public function test_profile_href(): void
    {
        $href = MissingInfoProfileTargets::profileHref(42, ['Telefon'], ['phone']);
        $this->assertStringStartsWith('/dashboard/applicants/42?', $href);
        $this->assertStringContainsString('need=Telefon', $href);
        $this->assertStringContainsString('highlight=phone', $href);
    }

    public function test_prefers_form_plan_profile_targets(): void
    {
        $targets = MissingInfoProfileTargets::targetsFor(
            ['Interessen'],
            [
                'missing' => [
                    [
                        'label' => 'Interessen',
                        'profile_targets' => ['about', 'work_residence_note'],
                    ],
                ],
            ],
        );
        $this->assertSame(['about', 'work_residence_note'], $targets);
    }
}
