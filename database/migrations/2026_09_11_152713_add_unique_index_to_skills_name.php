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
        // Remove duplicate skill names before adding the unique index
        Schema::table('skills', function (Blueprint $table) {
            // handled via raw query below
        });

        DB::statement('
            DELETE FROM skills
            WHERE id NOT IN (
                SELECT keep_id FROM (
                    SELECT MIN(id) AS keep_id FROM skills GROUP BY LOWER(name)
                ) AS keep_ids
            )
        ');

        Schema::table('skills', function (Blueprint $table) {
            $table->unique('name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('skills', function (Blueprint $table) {
            $table->dropUnique(['name']);
        });
    }
};
