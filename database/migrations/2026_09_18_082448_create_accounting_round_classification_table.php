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
        Schema::create('accounting_round_classification', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('accounting_round_id')->constrained()->cascadeOnDelete();
            $table->foreignId('icha_classification_id')->constrained()->restrictOnDelete();
            $table->unsignedTinyInteger('maximum_level')->nullable();
            $table->timestamps();

            $table->unique(['accounting_round_id', 'icha_classification_id'], 'round_classification_unique');
            $table->index(['icha_classification_id', 'accounting_round_id'], 'classification_round_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounting_round_classification');
    }
};
