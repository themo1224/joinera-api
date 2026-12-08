<?php

namespace Tests\Unit;

use App\Models\Profile;
use App\Support\DetectListingPathType;
use App\Support\ProfilePromptContext;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProfileDesiredPathTypesTest extends TestCase
{
    #[Test]
    public function path_types_from_desired_path_maps_scalar_and_either(): void
    {
        $this->assertSame(
            [DetectListingPathType::AUSBILDUNG],
            Profile::pathTypesFromDesiredPath('ausbildung'),
        );
        $this->assertSame(
            [DetectListingPathType::JOB],
            Profile::pathTypesFromDesiredPath('job'),
        );
        $this->assertSame(
            [DetectListingPathType::DUAL_STUDY],
            Profile::pathTypesFromDesiredPath('dual_study'),
        );
        $this->assertSame(
            [DetectListingPathType::AUSBILDUNG, DetectListingPathType::JOB],
            Profile::pathTypesFromDesiredPath('either'),
        );
        $this->assertSame([], Profile::pathTypesFromDesiredPath(null));
    }

    #[Test]
    public function desired_path_types_label_joins_german_labels(): void
    {
        $profile = Profile::make([
            'desired_path_types' => ['ausbildung', 'dual_study'],
        ]);

        $this->assertSame('Ausbildung, Duales Studium', $profile->desiredPathTypesLabel());
    }

    #[Test]
    public function prompt_context_uses_allowed_job_types_not_scalar_either(): void
    {
        $profile = Profile::make([
            'industry' => ['IT'],
            'language' => 'de',
            'education' => 'Abitur',
            'desired_path' => 'either',
            'desired_path_types' => ['ausbildung', 'dual_study'],
            'preferred_occupation' => 'Fachinformatiker',
        ]);

        $lines = ProfilePromptContext::lines($profile);
        $joined = implode("\n", $lines);

        $this->assertStringContainsString('Allowed job types: Ausbildung, Duales Studium', $joined);
        $this->assertStringNotContainsString('Desired path: either', $joined);
        $this->assertStringNotContainsString('Wunschweg: either', $joined);
    }
}
