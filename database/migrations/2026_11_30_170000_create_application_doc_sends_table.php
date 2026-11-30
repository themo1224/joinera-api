<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('application_doc_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('apply_attempt_id')->nullable()->constrained('apply_attempts')->nullOnDelete();
            $table->string('listing_title')->nullable();
            $table->string('company')->nullable();
            $table->string('site');
            $table->timestamp('sent_at');
            $table->string('cv_disk')->nullable();
            $table->string('cv_path')->nullable();
            $table->unsignedBigInteger('cv_size')->nullable();
            $table->string('cover_disk')->nullable();
            $table->string('cover_path')->nullable();
            $table->unsignedBigInteger('cover_size')->nullable();
            $table->timestamps();

            $table->index('application_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('application_doc_sends');
    }
};
