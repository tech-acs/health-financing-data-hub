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
        Schema::create('presentation_module_features', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 10);
            $table->string('module', 80);
            $table->foreignId('statistical_release_package_id')->constrained()->cascadeOnDelete();
            $table->foreignId('selected_by_user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['country_code', 'module', 'statistical_release_package_id'], 'presentation_features_unique');
            $table->index(['country_code', 'module', 'position']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('presentation_module_features');
    }
};
