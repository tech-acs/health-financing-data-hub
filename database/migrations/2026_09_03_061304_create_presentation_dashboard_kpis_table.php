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
        Schema::create('presentation_dashboard_kpis', function (Blueprint $table): void {
            $table->id();
            $table->string('country_code', 3);
            $table->foreignId('statistical_release_package_id')->constrained()->cascadeOnDelete();
            $table->foreignId('derived_indicator_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->string('editorial_label')->nullable();
            $table->text('editorial_explanation')->nullable();
            $table->decimal('target', 20, 8)->nullable();
            $table->decimal('warning_threshold', 20, 8)->nullable();
            $table->string('target_scope', 30)->nullable();
            $table->foreignId('selected_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['statistical_release_package_id', 'derived_indicator_id']);
            $table->index(['country_code', 'position']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('presentation_dashboard_kpis');
    }
};
