<?php

namespace Tests\Unit;

use App\Support\MergeProfileStructuredLists;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MergeProfileStructuredListsTest extends TestCase
{
    #[Test]
    public function it_merges_skills_by_normalized_name(): void
    {
        $merged = MergeProfileStructuredLists::mergeSkills(
            [['name' => 'HACCP', 'level' => null]],
            [
                ['name' => 'haccp', 'level' => 'advanced'],
                ['name' => 'Service', 'level' => null],
            ],
        );

        $this->assertCount(2, $merged);
        $names = collect($merged)->pluck('name')->map(fn ($n) => mb_strtolower((string) $n))->all();
        $this->assertContains('haccp', $names);
        $this->assertContains('service', $names);

        $haccp = collect($merged)->first(
            fn (array $row): bool => mb_strtolower((string) ($row['name'] ?? '')) === 'haccp'
        );
        $this->assertSame('advanced', $haccp['level'] ?? null);
    }

    #[Test]
    public function it_merges_education_and_experiences_with_dedupe(): void
    {
        $education = MergeProfileStructuredLists::mergeEducationEntries(
            [['level' => 'Abitur', 'institution' => 'Gymnasium X', 'start' => '2015']],
            [
                ['level' => 'Abitur', 'institution' => 'Gymnasium X', 'start' => '2015', 'status' => 'completed'],
                ['level' => 'Ausbildung', 'institution' => 'Hotel Y', 'program' => 'Koch'],
            ],
        );
        $this->assertCount(2, $education);

        $experiences = MergeProfileStructuredLists::mergeExperiences(
            [['title' => 'Koch', 'organization' => 'Hotel', 'start' => '2020']],
            [
                ['title' => 'Koch', 'organization' => 'Hotel', 'start' => '2020', 'description' => 'Küche'],
                ['title' => 'Praktikum', 'organization' => 'Cafe', 'start' => '2019'],
            ],
        );
        $this->assertCount(2, $experiences);
        $koch = collect($experiences)->first(
            fn (array $row): bool => ($row['title'] ?? null) === 'Koch'
        );
        $this->assertSame('Küche', $koch['description'] ?? null);
    }
}
