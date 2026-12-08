<?php

namespace Tests\Unit;

use App\Support\CvLanguageDisplay;
use PHPUnit\Framework\TestCase;

class CvLanguageDisplayTest extends TestCase
{
    public function test_dedupes_german_aliases_keeping_higher_level(): void
    {
        $list = CvLanguageDisplay::formatList([
            ['language' => 'Deutsch', 'level' => 'B1'],
            ['language' => 'German', 'level' => 'B2'],
            ['language' => 'Persisch', 'level' => 'native'],
            ['language' => 'English', 'level' => 'B1'],
        ]);

        $this->assertSame([
            'Deutsch (B2)',
            'Persisch (native)',
            'Englisch (B1)',
        ], $list);
    }
}
