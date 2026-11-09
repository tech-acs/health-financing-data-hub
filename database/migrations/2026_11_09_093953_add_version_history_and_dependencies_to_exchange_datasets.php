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
        Schema::create('exchange_dataset_editions', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 3);
            $table->string('dataset_key', 100);
            $table->string('coverage', 100);
            $table->unsignedInteger('last_version')->default(0);
            $table->unique(['country_code', 'dataset_key', 'coverage']);
        });
        Schema::table('exchange_datasets', function (Blueprint $table) {
            $table->foreignId('exchange_dataset_edition_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('version_number')->nullable();
            $table->boolean('is_current')->default(false);
            $table->index(['country_code', 'is_current']);
            $table->unique(['exchange_dataset_edition_id', 'version_number']);
        });
        Schema::create('dataset_dependencies', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 3);
            $table->string('input_kind', 30);
            $table->unsignedBigInteger('input_id');
            $table->string('output_kind', 30);
            $table->unsignedBigInteger('output_id');
            $table->unique(['country_code', 'input_kind', 'input_id', 'output_kind', 'output_id'], 'dataset_dependency_unique');
            $table->index(['country_code', 'input_kind', 'input_id']);
            $table->index(['country_code', 'output_kind', 'output_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dataset_dependencies');
        Schema::table('exchange_datasets', function (Blueprint $table) {
            $table->dropUnique(['exchange_dataset_edition_id', 'version_number']);
            $table->dropIndex(['country_code', 'is_current']);
            $table->dropConstrainedForeignId('exchange_dataset_edition_id');
            $table->dropColumn(['version_number', 'is_current']);
        });
        Schema::dropIfExists('exchange_dataset_editions');
    }
};
