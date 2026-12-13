<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('candidate_listing_matches', function (Blueprint $table) {
            $table->string('force_queue_reason', 500)->nullable()->after('force_queued_at');
        });
    }

    public function down(): void
    {
        Schema::table('candidate_listing_matches', function (Blueprint $table) {
            $table->dropColumn('force_queue_reason');
        });
    }
};
