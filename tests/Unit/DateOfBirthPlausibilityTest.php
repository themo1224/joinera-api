<?php

namespace Tests\Unit;

use App\Support\DateOfBirthPlausibility;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DateOfBirthPlausibilityTest extends TestCase
{
    #[Test]
    public function it_accepts_a_plausible_adult_dob(): void
    {
        $this->assertNull(DateOfBirthPlausibility::evaluate('1998-04-12', Carbon::parse('2026-11-30')));
    }

    #[Test]
    public function it_rejects_future_dob(): void
    {
        $this->assertSame(
            'future',
            DateOfBirthPlausibility::evaluate('2027-01-01', Carbon::parse('2026-11-30')),
        );
        $this->assertSame(
            'too_young',
            DateOfBirthPlausibility::evaluate('2026-11-30', Carbon::parse('2026-11-30')),
        );
    }

    #[Test]
    public function it_rejects_too_young_and_too_old(): void
    {
        $now = Carbon::parse('2026-11-30');
        $this->assertSame('too_young', DateOfBirthPlausibility::evaluate('2015-11-30', $now));
        $this->assertSame('too_old', DateOfBirthPlausibility::evaluate('1920-01-01', $now));
    }
}
