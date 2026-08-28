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
        Schema::create('application_score_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_score_id')->constrained('application_scores')->onDelete('cascade');
            $table->foreignId('criteria_id')->constrained('job_criterias')->onDelete('cascade');
            $table->integer('score');
            $table->integer('max_score');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('application_score_details');
    }
};
