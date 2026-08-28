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
        Schema::create('accounting_rounds', function (Blueprint $table) {
            $table->id();
            $table->uuid('round_id')->unique();
            $table->string('country_code', 3)->index();
            $table->string('name', 255);
            $table->text('description')->nullable();
            $table->string('status', 20)->index();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['country_code', 'name']);
        });

        Schema::create('accounting_round_reporting_period', function (Blueprint $table) {
            $table->id();
            $table->foreignId('accounting_round_id')->constrained('accounting_rounds')->cascadeOnDelete();
            $table->foreignId('reporting_period_id')->constrained('reporting_periods')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['accounting_round_id', 'reporting_period_id']);
            $table->index(['reporting_period_id', 'accounting_round_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounting_round_reporting_period');
        Schema::dropIfExists('accounting_rounds');
    }
};
