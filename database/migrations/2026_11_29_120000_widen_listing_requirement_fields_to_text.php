<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Postgres-only widen; SQLite already stores these as flexible text affinity.
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach ([
            'category',
            'language_requirement',
            'education_requirement',
            'url',
            'title',
            'company',
            'city',
        ] as $column) {
            DB::statement("ALTER TABLE listings ALTER COLUMN {$column} TYPE TEXT");
        }
    }

    public function down(): void
    {
        // Irreversible safely without truncating long values.
    }
};
