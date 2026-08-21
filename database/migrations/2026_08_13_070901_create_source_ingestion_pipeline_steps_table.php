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
        Schema::create('source_ingestion_pipeline_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_ingestion_pipeline_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('adapter_key', 100);
            $table->string('adapter_version', 50);
            $table->json('configuration')->nullable();
            $table->unique(['source_ingestion_pipeline_id', 'position']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('source_ingestion_pipeline_steps');
    }
};
