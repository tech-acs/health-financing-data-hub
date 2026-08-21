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
        Schema::create('source_ingestion_pipelines', function (Blueprint $table) {
            $table->id();
            $table->uuid('pipeline_id')->unique();
            $table->foreignId('data_source_id')->nullable()->constrained('data_sources')->nullOnDelete()->index();
            $table->foreignId('source_authorization_grant_id')->constrained()->cascadeOnDelete();
            $table->string('country_code', 3)->index();
            $table->string('name', 255);
            $table->text('description')->nullable();
            $table->string('version', 50);
            $table->string('status', 20)->index();
            $table->foreignId('created_by_user_id')->constrained('users');
            $table->foreignId('activated_by_user_id')->nullable()->constrained('users');
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->text('retirement_reason')->nullable();
            $table->unique(['source_authorization_grant_id', 'version']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('source_ingestion_pipelines');
    }
};
