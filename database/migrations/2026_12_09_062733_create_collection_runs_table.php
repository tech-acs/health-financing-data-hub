<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collection_runs', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 3);
            $table->foreignId('data_source_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_ingestion_pipeline_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_authorization_grant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('attempted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('warehouse_dataset_version_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('source_submission_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('channel', 30);
            $table->string('status', 30);
            $table->json('scope');
            $table->string('checksum', 64)->nullable();
            $table->string('failure_code', 40)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['country_code', 'data_source_id', 'created_at']);
            $table->index(['source_ingestion_pipeline_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collection_runs');
    }
};
