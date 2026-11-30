<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\ApplyAttempt;
use App\Models\Listing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class LiveProofReportCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMockingConsoleOutput();
    }

    public function test_live_proof_report_prints_json_and_writes_markdown(): void
    {
        $listing = Listing::factory()->create([
            'apply_url' => 'https://acme.softgarden.io/job/1/apply',
        ]);
        $application = Application::factory()->applying()->for($listing)->create();
        ApplyAttempt::factory()->success('proof-ok')->create([
            'application_id' => $application->id,
            'created_at' => now()->subDay(),
            'form_plan' => [
                'confirmation' => ['detected' => true],
                'submit_clicked' => true,
                'ats_hint' => 'softgarden',
            ],
        ]);

        $dir = storage_path('app/live-proof');
        File::ensureDirectoryExists($dir);
        $weekFile = $dir.DIRECTORY_SEPARATOR.now()->format('o-\WW').'.md';
        if (is_file($weekFile)) {
            unlink($weekFile);
        }

        $exit = Artisan::call('joinera:live-proof-report', ['--days' => 7, '--write' => true]);
        $this->assertSame(0, $exit);

        $output = Artisan::output();
        $this->assertStringContainsString('"plan": 44', $output);
        $this->assertStringContainsString('"weekVolume"', $output);
        $this->assertStringContainsString('"meetsWeeklyEligibleN": false', $output);
        $this->assertStringContainsString('"volumePass": false', $output);
        $this->assertStringContainsString('Wrote ', $output);

        $this->assertFileExists($weekFile);
        $markdown = (string) file_get_contents($weekFile);
        $this->assertStringContainsString('# Live proof report (Plan 44)', $markdown);
        $this->assertStringContainsString('| softgarden |', $markdown);
        $this->assertStringContainsString('submit_clicked:', $markdown);
        $this->assertStringContainsString('PASS Softgarden stretch', $markdown);
        $this->assertStringContainsString('Week volume:', $markdown);
        $this->assertStringContainsString('MISS', $markdown);
        $this->assertStringContainsString('## Staff residual (Plan 45)', $markdown);
        $this->assertStringContainsString('Residual challenge rate', $markdown);
    }
}
