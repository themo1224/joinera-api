<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('candidate_listing_matches', function (Blueprint $table) {
            $table->string('force_queued_from_hard_skip_reason')->nullable()->after('force_queue_reason');
        });
    }

    public function down(): void
    {
        Schema::table('candidate_listing_matches', function (Blueprint $table) {
            $table->dropColumn('force_queued_from_hard_skip_reason');
        });
    }
};
