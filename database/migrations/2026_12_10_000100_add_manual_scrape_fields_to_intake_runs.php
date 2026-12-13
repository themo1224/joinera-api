<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_runs', function (Blueprint $table): void {
            $table->string('trigger', 32)->default('system')->after('finished_at');
            $table->unsignedInteger('lookback_days')->nullable()->after('trigger');
            $table->json('expected_sites')->nullable()->after('lookback_days');
        });
    }

    public function down(): void
    {
        Schema::table('intake_runs', function (Blueprint $table): void {
            $table->dropColumn(['trigger', 'lookback_days', 'expected_sites']);
        });
    }
};
