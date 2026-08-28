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
        Schema::create('accounting_round_inputs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('accounting_round_id')->constrained('accounting_rounds')->cascadeOnDelete();
            $table->foreignId('canonical_sha_fact_id')->constrained('canonical_sha_facts')->restrictOnDelete();
            $table->foreignId('source_decision_id')->nullable()->constrained('source_decisions')->restrictOnDelete();
            $table->foreignId('selected_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['accounting_round_id', 'canonical_sha_fact_id']);
            $table->index(['canonical_sha_fact_id', 'accounting_round_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounting_round_inputs');
    }
};
