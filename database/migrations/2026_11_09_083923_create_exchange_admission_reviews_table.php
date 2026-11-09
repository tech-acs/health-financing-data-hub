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
        Schema::create('exchange_admission_reviews', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 3)->index();
            $table->foreignId('processing_run_id')->constrained()->restrictOnDelete();
            $table->string('output_name');
            $table->string('status')->index();
            $table->json('access_conditions');
            $table->json('findings');
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->unique(['processing_run_id', 'output_name']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('exchange_admission_reviews');
    }
};
