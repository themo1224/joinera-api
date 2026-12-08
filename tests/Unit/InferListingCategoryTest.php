<?php

namespace Tests\Unit;

use App\Support\IndustryTaxonomy;
use PHPUnit\Framework\TestCase;

class InferListingCategoryTest extends TestCase
{
    public function test_infers_pflegefachkraft_from_title(): void
    {
        $this->assertSame(
            'pflegefachkraft',
            IndustryTaxonomy::inferCategoryFromTitle('Ausbildung zur Pflegefachkraft (m/w/d)'),
        );
    }

    public function test_infers_pflegehelfer_from_title(): void
    {
        $this->assertSame(
            'pflegehelfer',
            IndustryTaxonomy::inferCategoryFromTitle('Pflegehelfer in der stationären Altenpflege'),
        );
    }

    public function test_returns_null_for_unrelated_title(): void
    {
        $this->assertNull(
            IndustryTaxonomy::inferCategoryFromTitle('Kaufmann für Büromanagement'),
        );
    }
}
