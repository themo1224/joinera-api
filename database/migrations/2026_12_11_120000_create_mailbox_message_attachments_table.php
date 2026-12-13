<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mailbox_message_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mailbox_message_id')->constrained('mailbox_messages')->cascadeOnDelete();
            $table->string('filename');
            $table->string('mime_type')->default('application/octet-stream');
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->string('storage_disk')->default('local');
            $table->string('storage_path');
            $table->string('imap_section')->nullable();
            $table->timestamps();

            $table->unique(['mailbox_message_id', 'imap_section']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mailbox_message_attachments');
    }
};