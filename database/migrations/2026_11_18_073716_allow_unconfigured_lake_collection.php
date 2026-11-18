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
        Schema::table('warehouse_dataset_versions', function (Blueprint $table) {
            $table->foreignId('source_ingestion_pipeline_id')->nullable()->change();
            $table->foreignId('source_authorization_grant_id')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('warehouse_dataset_versions', function (Blueprint $table) {
            $table->foreignId('source_ingestion_pipeline_id')->nullable(false)->change();
            $table->foreignId('source_authorization_grant_id')->nullable(false)->change();
        });
    }
};
