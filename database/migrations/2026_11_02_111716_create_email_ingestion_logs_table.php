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
        Schema::create('email_ingestion_logs', function (Blueprint $table) {
            $table->id();
            $table->string('message_id')->unique()->index();
            $table->unsignedBigInteger('message_uid')->nullable()->index();
            $table->string('sender')->nullable();
            $table->string('subject')->nullable();
            $table->string('candidate_email')->nullable();
            $table->string('status')->default('success'); // success, skipped, failed
            $table->text('reason')->nullable();
            $table->foreignId('application_id')->nullable()->constrained('applications')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('email_ingestion_logs');
    }
};
