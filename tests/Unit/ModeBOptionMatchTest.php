<?php

namespace Tests\Unit;

use App\Support\ModeBOptionMatch;
use PHPUnit\Framework\TestCase;

class ModeBOptionMatchTest extends TestCase
{
    public function test_resolve_exact_and_case(): void
    {
        $opts = ['Bitte wählen', 'Deutschland', 'Österreich'];
        $this->assertSame('Deutschland', ModeBOptionMatch::resolve('deutschland', $opts));
        $this->assertSame('Deutschland', ModeBOptionMatch::resolve('Germany', $opts));
        $this->assertNull(ModeBOptionMatch::resolve('Frankreich', $opts));
    }

    public function test_best_effort_skips_placeholder(): void
    {
        $opts = ['Bitte wählen', 'Musik', 'Sport'];
        $this->assertSame('Musik', ModeBOptionMatch::bestEffort($opts));
        $this->assertSame('Sport', ModeBOptionMatch::bestEffort($opts, ['Sport']));
    }

    public function test_is_placeholder(): void
    {
        $this->assertTrue(ModeBOptionMatch::isPlaceholder('Bitte wählen'));
        $this->assertTrue(ModeBOptionMatch::isPlaceholder('Bitte wählen...'));
        $this->assertTrue(ModeBOptionMatch::isPlaceholder('Bitte wählen…'));
        $this->assertFalse(ModeBOptionMatch::isPlaceholder('Ja'));
    }

    public function test_best_effort_skips_ellipsis_placeholder(): void
    {
        $opts = ['Bitte wählen...', 'ja', 'nein'];
        $this->assertSame('ja', ModeBOptionMatch::bestEffort($opts));
        $this->assertSame('nein', ModeBOptionMatch::bestEffort($opts, ['nein']));
        $this->assertNull(ModeBOptionMatch::resolve('Bitte wählen...', $opts));
    }
}
