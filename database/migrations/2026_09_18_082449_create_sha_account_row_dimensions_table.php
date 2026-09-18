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
        Schema::create('sha_account_row_dimensions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sha_account_row_id')->constrained()->cascadeOnDelete();
            $table->foreignId('icha_classification_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('icha_code_id');
            $table->timestamps();

            $table->unique(['sha_account_row_id', 'icha_classification_id'], 'row_classification_unique');
            $table->foreign(['icha_code_id', 'icha_classification_id'], 'row_dimension_code_classification_foreign')
                ->references(['id', 'icha_classification_id'])
                ->on('icha_codes')
                ->restrictOnDelete();
            $table->index(['icha_classification_id', 'icha_code_id'], 'classification_code_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sha_account_row_dimensions');
    }
};
