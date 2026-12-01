<?php

namespace Tests\Unit;

use App\Enums\ListingKind;
use App\Models\Listing;
use App\Support\DetectListingPathType;
use Tests\TestCase;

class DetectListingPathTypeTest extends TestCase
{
    public function test_job_kind_is_job(): void
    {
        $listing = Listing::make([
            'kind' => ListingKind::Job,
            'title' => 'Software Engineer',
        ]);

        $this->assertSame('job', (new DetectListingPathType)->handle($listing));
    }

    public function test_ausbildung_kind_without_dual_title(): void
    {
        $listing = Listing::make([
            'kind' => ListingKind::Ausbildung,
            'title' => 'Ausbildung zum Fachinformatiker',
        ]);

        $this->assertSame('ausbildung', (new DetectListingPathType)->handle($listing));
    }

    public function test_dual_title_detected_as_dual_study(): void
    {
        $listing = Listing::make([
            'kind' => ListingKind::Ausbildung,
            'title' => 'Duales Studium Online Marketing (B.A.)',
        ]);

        $this->assertSame('dual_study', (new DetectListingPathType)->handle($listing));
    }
}
