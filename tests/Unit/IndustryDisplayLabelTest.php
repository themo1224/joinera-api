<?php

namespace Tests\Unit;

use App\Support\IndustryDisplayLabel;
use PHPUnit\Framework\TestCase;

class IndustryDisplayLabelTest extends TestCase
{
    public function test_maps_catalog_slugs_to_german_labels(): void
    {
        $this->assertSame('Krankenhaus', IndustryDisplayLabel::forSlug('krankenhaus'));
        $this->assertSame('Ambulante Pflege', IndustryDisplayLabel::forSlug('ambulante_pflege'));
        $this->assertSame('Pflegefachkraft', IndustryDisplayLabel::forSlug('pflegefachkraft'));
    }

    public function test_join_dedupes_shared_child_labels(): void
    {
        $joined = IndustryDisplayLabel::join([
            'krankenhaus',
            'assistenz_krankenhaus',
            'ambulante_pflege',
            'assistenz_ambulant',
        ]);

        $this->assertSame('Krankenhaus, Ambulante Pflege', $joined);
        $this->assertStringNotContainsString('ambulante_pflege', $joined);
        $this->assertStringNotContainsString('_', $joined);
    }

    public function test_unknown_snake_case_is_humanized(): void
    {
        $this->assertSame('Foo Bar', IndustryDisplayLabel::forSlug('foo_bar'));
    }
}
