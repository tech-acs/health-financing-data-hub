<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('built_in_pipeline_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('country_code');
            $table->foreignId('executed_by_user_id')->constrained('users');
            $table->foreignId('warehouse_dataset_version_id')->constrained();
            $table->string('pipeline');
            $table->string('pipeline_version');
            $table->string('configuration_version');
            $table->string('input_checksum');
            $table->string('status');
            $table->json('configuration');
            $table->json('output');
            $table->json('findings');
            $table->timestamps();
            $table->index(['country_code', 'executed_by_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('built_in_pipeline_runs');
    }
};
