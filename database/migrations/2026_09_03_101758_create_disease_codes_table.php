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
        Schema::create('disease_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('disease_classification_id')->constrained()->cascadeOnDelete();
            $table->string('code', 50);
            $table->string('title', 500);
            $table->unsignedTinyInteger('level');
            $table->string('parent_code', 50)->nullable();
            $table->boolean('is_selectable')->default(true);
            $table->string('source_reference', 255)->nullable();
            $table->timestamps();
            $table->unique(['disease_classification_id', 'code']);
            $table->index(['disease_classification_id', 'parent_code']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('disease_codes');
    }
};
