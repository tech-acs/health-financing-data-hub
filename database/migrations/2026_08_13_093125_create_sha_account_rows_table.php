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
        Schema::create('sha_account_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sha_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('canonical_sha_fact_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('source_decision_id')->nullable()->constrained('source_decisions')->restrictOnDelete()->index();
            $table->unsignedBigInteger('sha_balancing_adjustment_id')->nullable()->unique();
            $table->string('hc', 255)->nullable();
            $table->string('hp', 255)->nullable();
            $table->string('hf', 255)->nullable();
            $table->string('fs', 255)->nullable();
            $table->string('expenditure_type', 30);
            $table->decimal('value', 24, 8)->nullable();
            $table->string('unit', 100);
            $table->string('value_type', 30);
            $table->string('coverage_status', 20);
            $table->json('lineage');
            $table->timestamps();

            $table->index(['sha_account_id', 'expenditure_type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sha_account_rows');
    }
};
