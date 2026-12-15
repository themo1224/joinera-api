<?php

use App\Jobs\SyncAllReadyGmxMailboxesJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Q12 bulk board discovery is biweekly Python intake (deploy/run_board_intake_upsert.py),
// not nightly Laravel RunSiteIntake. See docs/BOARD_INTAKE_PHASES.md Phase 5.
Schedule::job(new SyncAllReadyGmxMailboxesJob)->everyTenMinutes();
Schedule::command('apply:reclaim-stale-attempts')->everyFiveMinutes();
Schedule::command('apply:advance-serial-queue')->everyMinute();
Schedule::command('apply:expire-staff-sessions')->everyMinute();
