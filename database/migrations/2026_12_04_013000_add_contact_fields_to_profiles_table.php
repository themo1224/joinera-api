<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table): void {
            $table->string('phone', 64)->nullable()->after('about');
            $table->string('street', 255)->nullable()->after('phone');
            $table->string('house_number', 64)->nullable()->after('street');
            $table->string('postal_code', 32)->nullable()->after('house_number');
            $table->string('residence_city', 255)->nullable()->after('postal_code');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table): void {
            $table->dropColumn(['phone', 'street', 'house_number', 'postal_code', 'residence_city']);
        });
    }
};
