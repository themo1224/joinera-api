<?php

namespace Tests\Unit;

use App\Support\OccupationGoalMatch;
use PHPUnit\Framework\TestCase;

class OccupationGoalMatchTest extends TestCase
{
    public function test_preferred_pflegefachkraft_is_strong_on_fachkraft_title(): void
    {
        $result = OccupationGoalMatch::evaluate(
            'Pflegefachkraft',
            'Ausbildung zur Pflegefachfrau (m/w/d)',
        );

        $this->assertSame('strong', $result['quality']);
        $this->assertSame('pflegefachkraft', $result['title_family']);
        $this->assertSame('occupation_family_match', $result['reason']);
    }

    public function test_helfer_is_adjacent_below_pflegefachkraft_goal(): void
    {
        $result = OccupationGoalMatch::evaluate(
            'Pflegefachkraft',
            'Pflegehelfer (m/w/d) in der Altenpflege',
        );

        $this->assertSame('adjacent', $result['quality']);
        $this->assertSame('pflegehelfer', $result['title_family']);
        $this->assertSame('adjacent_ladder_below_goal', $result['reason']);
    }

    public function test_unrelated_title_is_none(): void
    {
        $result = OccupationGoalMatch::evaluate(
            'Pflegefachkraft',
            'Koch in der Systemküche',
        );

        $this->assertSame('none', $result['quality']);
        $this->assertSame('title_no_overlap', $result['reason']);
    }

    public function test_generic_fachkraft_lagerlogistik_is_not_partial(): void
    {
        $result = OccupationGoalMatch::evaluate(
            'Pflegefachkraft',
            'Ausbildung Fachkraft für Lagerlogistik (m/w/d)',
        );

        $this->assertSame('none', $result['quality']);
    }
}
