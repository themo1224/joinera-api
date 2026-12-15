<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('apply_staff_sessions', function (Blueprint $table) {
            $table->id();
            $table->uuid('worker_session_id')->unique();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('block_event_id')->nullable()->constrained('block_events')->nullOnDelete();
            $table->foreignId('apply_attempt_id')->nullable()->constrained('apply_attempts')->nullOnDelete();
            $table->string('kind', 64);
            $table->string('status', 32)->default('waiting_staff');
            $table->text('live_view_url');
            $table->string('page_url', 2048)->nullable();
            $table->timestamp('expires_at');
            $table->foreignId('claimed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('resumed_at')->nullable();
            $table->timestamp('abandoned_at')->nullable();
            $table->timestamps();

            $table->index(['application_id', 'status']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('apply_staff_sessions');
    }
};
