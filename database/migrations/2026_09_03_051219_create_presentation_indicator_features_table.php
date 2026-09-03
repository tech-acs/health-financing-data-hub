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
        Schema::create('presentation_indicator_features', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 3);
            $table->foreignId('statistical_release_package_id')->constrained()->cascadeOnDelete();
            $table->foreignId('derived_indicator_id')->constrained()->restrictOnDelete();
            $table->foreignId('selected_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['statistical_release_package_id', 'derived_indicator_id']);
            $table->index(['country_code', 'derived_indicator_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('presentation_indicator_features');
    }
};
