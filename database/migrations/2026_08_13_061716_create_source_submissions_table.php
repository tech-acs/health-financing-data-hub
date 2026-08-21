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
        Schema::create('source_submissions', function (Blueprint $table) {
            $table->id();
            $table->uuid('submission_id')->unique();
            $table->foreignId('data_source_id')->nullable()->constrained('data_sources')->nullOnDelete()->index();
            $table->foreignId('source_authorization_grant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('source_owner_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('submitted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('country_code', 3)->nullable()->index();
            $table->string('channel', 40);
            $table->string('status', 20)->index();
            $table->string('publisher', 255)->nullable();
            $table->string('source_name', 255)->nullable();
            $table->string('source_system', 255)->nullable();
            $table->json('concepts')->nullable();
            $table->string('period', 50)->nullable();
            $table->string('period_type', 50)->nullable();
            $table->string('geography', 100)->nullable();
            $table->string('grain', 100)->nullable();
            $table->string('format', 100)->nullable();
            $table->string('units', 100)->nullable();
            $table->string('currency_basis', 100)->nullable();
            $table->string('vintage', 100)->nullable();
            $table->timestamp('extracted_at')->nullable();
            $table->timestamp('submitted_at');
            $table->string('contact', 255)->nullable();
            $table->string('provenance_uri', 2048)->nullable();
            $table->string('external_reference', 2048)->nullable();
            $table->string('file_path', 2048)->nullable();
            $table->longText('payload_content')->nullable();
            $table->string('original_filename', 255)->nullable();
            $table->string('checksum', 64)->nullable()->index();
            $table->json('findings')->nullable();
            $table->json('raw_metadata')->nullable();
            $table->foreignId('corrects_submission_id')->nullable()->constrained('source_submissions')->nullOnDelete();
            $table->foreignId('duplicate_of_id')->nullable()->constrained('source_submissions')->nullOnDelete();
            $table->timestamps();

            $table->index(['source_authorization_grant_id', 'status']);
            $table->index(['submitted_by_user_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('source_submissions');
    }
};
