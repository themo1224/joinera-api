<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Btree on listings.country for the rematch DE prefilter
     * (`country IS NULL OR country = '' OR country = 'DE'`).
     * Intake already stores country uppercase (UpsertListing::nullableCountry).
     * Not an expression index.
     */
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->index('country');
        });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropIndex(['country']);
        });
    }
};
