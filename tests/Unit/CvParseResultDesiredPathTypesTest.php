<?php

namespace Tests\Unit;

use App\Support\CvParseResult;
use App\Support\DetectListingPathType;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CvParseResultDesiredPathTypesTest extends TestCase
{
    #[Test]
    public function present_structured_fields_syncs_desired_path_types_from_scalar(): void
    {
        $result = new CvParseResult(desiredPath: 'job');

        $fields = $result->presentStructuredFields();

        $this->assertSame('job', $fields['desired_path']);
        $this->assertSame([DetectListingPathType::JOB], $fields['desired_path_types']);
    }

    #[Test]
    public function present_structured_fields_maps_either_without_dual_study(): void
    {
        $result = new CvParseResult(desiredPath: 'either');

        $fields = $result->presentStructuredFields();

        $this->assertSame(
            [DetectListingPathType::AUSBILDUNG, DetectListingPathType::JOB],
            $fields['desired_path_types'],
        );
    }
}
