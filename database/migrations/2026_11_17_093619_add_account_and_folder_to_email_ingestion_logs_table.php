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
        Schema::table('email_ingestion_logs', function (Blueprint $table) {
            $table->string('account', 50)->nullable()->after('message_uid')->index();
            $table->string('folder', 100)->nullable()->after('account')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('email_ingestion_logs', function (Blueprint $table) {
            $table->dropIndex(['account']);
            $table->dropIndex(['folder']);
            $table->dropColumn(['account', 'folder']);
        });
    }
};
