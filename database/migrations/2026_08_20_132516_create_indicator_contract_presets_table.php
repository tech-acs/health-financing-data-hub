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
        Schema::create('indicator_contract_presets', function (Blueprint $table) {
            $table->id();
            $table->string('code', 100)->unique();
            $table->string('version', 50)->default('indicator-v1');
            $table->string('title', 255);
            $table->string('domain', 100);
            $table->text('definition');
            $table->text('numerator');
            $table->text('denominator');
            $table->string('unit', 100);
            $table->string('period', 100);
            $table->string('source_path', 500);
            $table->text('calculation_method');
            $table->json('quality_rules');
            $table->json('limitations')->nullable();
            $table->json('dependency_requirements');
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('indicator_contract_presets');
    }
};
