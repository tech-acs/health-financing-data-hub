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
        Schema::create('source_decision_candidates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_decision_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staged_source_id')->constrained()->restrictOnDelete();
            $table->string('classification', 30);
            $table->json('value_snapshot')->nullable();
            $table->json('assessment');
            $table->string('discrepancy_type', 50);
            $table->text('assessment_notes')->nullable();
            $table->timestamps();

            $table->unique(['source_decision_id', 'staged_source_id']);
            $table->index(['source_decision_id', 'classification']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('source_decision_candidates');
    }
};
