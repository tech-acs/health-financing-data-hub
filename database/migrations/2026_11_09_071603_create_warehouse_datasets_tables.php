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
        Schema::create('warehouse_dataset_series', function (Blueprint $table) {
            $table->id();
            $table->foreignId('data_source_id')->constrained()->restrictOnDelete();
            $table->string('country_code', 3);
            $table->string('name');
            $table->unique(['data_source_id', 'name']);
            $table->index('country_code');
            $table->timestamps();
        });
        Schema::create('warehouse_dataset_editions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_dataset_series_id')->constrained('warehouse_dataset_series')->restrictOnDelete();
            $table->string('coverage', 100);
            $table->foreignId('current_version_id')->nullable();
            $table->unique(['warehouse_dataset_series_id', 'coverage']);
            $table->timestamps();
        });
        Schema::create('warehouse_dataset_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_dataset_edition_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_ingestion_pipeline_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_authorization_grant_id')->constrained()->restrictOnDelete();
            $table->foreignId('collected_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('country_code', 3);
            $table->unsignedInteger('version_number');
            $table->string('status', 30);
            $table->string('format', 20);
            $table->string('original_filename')->nullable();
            $table->string('provenance_uri', 2048)->nullable();
            $table->string('file_path');
            $table->string('checksum', 64);
            $table->json('preview')->nullable();
            $table->json('findings')->nullable();
            $table->json('pipeline_manifest')->nullable();
            $table->unique(['warehouse_dataset_edition_id', 'version_number'], 'warehouse_edition_version_unique');
            $table->index(['country_code', 'status']);
            $table->timestamps();
        });
        Schema::table('warehouse_dataset_editions', function (Blueprint $table) {
            $table->foreign('current_version_id')->references('id')->on('warehouse_dataset_versions')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('warehouse_dataset_versions');
        Schema::dropIfExists('warehouse_dataset_editions');
        Schema::dropIfExists('warehouse_dataset_series');
    }
};
