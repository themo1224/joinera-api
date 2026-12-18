<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_alerts', function (Blueprint $table) {
            $table->timestamp('read_at')->nullable()->after('payload');
            $table->index('read_at');
            $table->index('kind');
        });
    }

    public function down(): void
    {
        Schema::table('admin_alerts', function (Blueprint $table) {
            $table->dropIndex(['read_at']);
            $table->dropIndex(['kind']);
            $table->dropColumn('read_at');
        });
    }
};
