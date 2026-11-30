<?php

namespace Tests\Unit;

use App\Support\StrongPortalPassword;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StrongPortalPasswordTest extends TestCase
{
    #[Test]
    public function it_accepts_strong_passwords(): void
    {
        $this->assertTrue(StrongPortalPassword::isValid('GmxSecret1!'));
        $this->assertTrue(StrongPortalPassword::isValid('Portal1!ok'));
    }

    #[Test]
    public function it_rejects_weak_passwords(): void
    {
        $this->assertFalse(StrongPortalPassword::isValid('short1!'));
        $this->assertFalse(StrongPortalPassword::isValid('noupperdigitspecial'));
        $this->assertFalse(StrongPortalPassword::isValid('NoDigits!!'));
        $this->assertFalse(StrongPortalPassword::isValid('NoSpecial12'));
        $this->assertFalse(StrongPortalPassword::isValid('1234567890!'));
    }
}
