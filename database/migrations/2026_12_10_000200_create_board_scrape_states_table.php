<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('board_scrape_states', function (Blueprint $table): void {
            $table->id();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamps();
        });

        DB::table('board_scrape_states')->insert([
            'id' => 1,
            'last_success_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('board_scrape_states');
    }
};
