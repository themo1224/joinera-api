<?php

namespace Tests\Unit;

use App\Models\Listing;
use App\Support\AtsHintFromUrl;
use App\Support\LiveProofCohortValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LiveProofCohortValidatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_form_path_hint_likely_for_softgarden_bewerbung(): void
    {
        $v = new LiveProofCohortValidator;

        $this->assertSame('likely', $v->formPathHint('https://obeta.softgarden.io/job/1/Bewerbung'));
        $this->assertSame('likely', $v->formPathHint('https://jobdb.softgarden.de/jobdb/public/jobposting/applyonline/click?jp=1'));
        $this->assertSame('likely', $v->formPathHint('https://karriere.swisslife-select.de/apply/1'));
        $this->assertSame('uncertain', $v->formPathHint('https://acme.softgarden.io/karriere'));
        $this->assertSame('uncertain', $v->formPathHint(''));
    }

    public function test_validate_empty_listing_ids_fails(): void
    {
        $result = (new LiveProofCohortValidator)->validate([
            'target_n' => 25,
            'softgarden_target' => 8,
            'listing_ids' => [],
        ]);

        $this->assertFalse($result['ok']);
        $this->assertSame(0, $result['listing_count']);
        $this->assertFalse($result['meets_total']);
        $this->assertFalse($result['meets_softgarden']);
        $this->assertNotEmpty($result['errors']);
    }

    public function test_validate_unknown_listing_id_fails(): void
    {
        $result = (new LiveProofCohortValidator)->validate([
            'target_n' => 1,
            'softgarden_target' => 1,
            'listing_ids' => [999_001],
        ]);

        $this->assertFalse($result['ok']);
        $this->assertContains('listing_id 999001 not found', $result['errors']);
        $this->assertSame(
            [['listing_id' => 999001, 'reason' => 'listing_not_found']],
            $result['rejected_in_cohort'],
        );
    }

    public function test_validate_rejects_board_and_homepage_urls_in_cohort(): void
    {
        $board = Listing::factory()->create([
            'source' => 'azubiyo',
            'apply_url' => 'https://www.azubiyo.de/stellen/1/bewerben',
        ]);
        $home = Listing::factory()->create([
            'source' => 'azubiyo',
            'apply_url' => 'https://www.employer.de/',
        ]);

        $result = (new LiveProofCohortValidator)->validate([
            'target_n' => 2,
            'softgarden_target' => 1,
            'listing_ids' => [$board->id, $home->id],
        ]);

        $this->assertFalse($result['ok']);
        $this->assertSame(0, $result['softgarden_curated_count']);
        $reasons = array_column($result['rejected_in_cohort'], 'reason');
        $this->assertContains('board_only_apply_url', $reasons);
        $this->assertContains('homepage_only_apply_url', $reasons);
    }

    public function test_validate_passes_when_total_and_softgarden_targets_met(): void
    {
        $softgarden = [];
        for ($i = 0; $i < 8; $i++) {
            $softgarden[] = Listing::factory()->create([
                'source' => 'azubiyo',
                'apply_url' => 'https://acme'.$i.'.softgarden.io/job/'.$i.'/Bewerbung',
            ]);
        }
        $swiss = Listing::factory()->create([
            'source' => 'azubiyo',
            'apply_url' => 'https://karriere.swisslife-select.de/apply/99',
        ]);
        // 8 softgarden + 1 swiss = 9 curated; need 25 total → 16 other usable
        $other = [];
        for ($i = 0; $i < 16; $i++) {
            $other[] = Listing::factory()->create([
                'source' => 'azubiyo',
                'apply_url' => 'https://firma'.$i.'.example.test/jobs/apply/'.$i,
            ]);
        }

        $ids = array_map(
            static fn (Listing $l): int => (int) $l->id,
            [...$softgarden, $swiss, ...$other],
        );

        $result = (new LiveProofCohortValidator)->validate([
            'target_n' => 25,
            'softgarden_target' => 8,
            'listing_ids' => $ids,
        ]);

        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame(25, $result['listing_count']);
        $this->assertSame(9, $result['softgarden_curated_count']);
        $this->assertTrue($result['meets_total']);
        $this->assertTrue($result['meets_softgarden']);
        $this->assertSame([], $result['errors']);
    }

    public function test_validate_fails_when_softgarden_under_target_even_if_total_ok(): void
    {
        $ids = [];
        for ($i = 0; $i < 25; $i++) {
            $ids[] = (int) Listing::factory()->create([
                'source' => 'azubiyo',
                'apply_url' => 'https://firma'.$i.'.example.test/jobs/apply/'.$i,
            ])->id;
        }
        // Only 2 Softgarden
        $ids[0] = (int) Listing::factory()->create([
            'source' => 'azubiyo',
            'apply_url' => 'https://a.softgarden.io/job/1/Bewerbung',
        ])->id;
        $ids[1] = (int) Listing::factory()->create([
            'source' => 'azubiyo',
            'apply_url' => 'https://b.softgarden.io/job/2/Bewerbung',
        ])->id;

        $result = (new LiveProofCohortValidator)->validate([
            'target_n' => 25,
            'softgarden_target' => 8,
            'listing_ids' => $ids,
        ]);

        $this->assertFalse($result['ok']);
        $this->assertTrue($result['meets_total']);
        $this->assertFalse($result['meets_softgarden']);
        $this->assertSame(2, $result['softgarden_curated_count']);
    }

    public function test_classify_listing_marks_softgarden_usable_and_weak_reject(): void
    {
        $v = new LiveProofCohortValidator;
        $good = Listing::factory()->create([
            'source' => 'azubiyo',
            'apply_url' => 'https://obeta.softgarden.io/job/1/Bewerbung',
        ]);
        $weak = Listing::factory()->create([
            'source' => 'azubiyo',
            'apply_url' => 'https://www.sbh-nordost.de/de',
        ]);

        $goodRow = $v->classifyListing($good);
        $this->assertTrue($goodRow['usable']);
        $this->assertTrue($goodRow['softgarden_curated']);
        $this->assertSame(AtsHintFromUrl::BUCKET_SOFTGARDEN, $goodRow['ats']);
        $this->assertSame('likely', $goodRow['form_path_hint']);
        $this->assertNull($goodRow['reject_reason']);

        $weakRow = $v->classifyListing($weak);
        $this->assertFalse($weakRow['usable']);
        $this->assertSame('weak_company_apply_url', $weakRow['reject_reason']);
    }
}
