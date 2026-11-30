<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class CompanySiteGoLiveCheckCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMockingConsoleOutput();
    }

    public function test_go_live_check_passes_hard_gates_and_warns_on_low_daily_cap(): void
    {
        config([
            'joinera.mode_b.driver' => 'http',
            'joinera.mode_b.worker_url' => 'http://127.0.0.1:3100',
            'joinera.mode_b.worker_secret' => 'test-secret',
            'joinera.mode_b.allow_board_apply' => false,
            'joinera.apply.cap' => 10,
            'joinera.apply.cap_window' => 'daily',
        ]);

        $exit = Artisan::call('joinera:company-site-go-live-check');
        $this->assertSame(0, $exit);

        $output = Artisan::output();
        $this->assertStringContainsString('"pass": true', $output);
        $this->assertStringContainsString('"id": "apply_cap_week1_n25"', $output);
        $this->assertStringContainsString('"warn": true', $output);
        $this->assertStringContainsString('"supports_single_candidate_n25": false', $output);
        $this->assertStringContainsString('JOINERA_APPLY_CAP', $output);
    }

    public function test_go_live_check_apply_cap_warn_clears_when_weekly_or_cap_25(): void
    {
        config([
            'joinera.mode_b.driver' => 'http',
            'joinera.mode_b.worker_url' => 'http://127.0.0.1:3100',
            'joinera.mode_b.worker_secret' => 'test-secret',
            'joinera.mode_b.allow_board_apply' => false,
            'joinera.apply.cap' => 25,
            'joinera.apply.cap_window' => 'weekly',
        ]);

        $exit = Artisan::call('joinera:company-site-go-live-check');
        $this->assertSame(0, $exit);

        $output = Artisan::output();
        $this->assertStringContainsString('"id": "apply_cap_week1_n25"', $output);
        $this->assertStringContainsString('"warn": false', $output);
        $this->assertStringContainsString('"supports_single_candidate_n25": true', $output);
    }

    public function test_go_live_check_fails_when_board_apply_enabled(): void
    {
        config([
            'joinera.mode_b.driver' => 'http',
            'joinera.mode_b.worker_url' => 'http://127.0.0.1:3100',
            'joinera.mode_b.worker_secret' => 'test-secret',
            'joinera.mode_b.allow_board_apply' => true,
            'joinera.apply.cap' => 25,
            'joinera.apply.cap_window' => 'weekly',
        ]);

        $exit = Artisan::call('joinera:company-site-go-live-check');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('"pass": false', Artisan::output());
    }
}
