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
        Schema::table('source_submissions', function (Blueprint $table) {
            $table->json('raw_metadata')->nullable();
            $table->foreignId('corrects_submission_id')->nullable()->constrained('source_submissions')->nullOnDelete();
            $table->foreignId('duplicate_of_id')->nullable()->constrained('source_submissions')->nullOnDelete();

            $table->foreignId('source_authorization_grant_id')->nullable()->change();
            $table->foreignId('source_owner_id')->nullable()->change();
            $table->string('country_code', 3)->nullable()->change();
            $table->string('publisher')->nullable()->change();
            $table->string('source_name')->nullable()->change();
            $table->string('source_system')->nullable()->change();
            $table->json('concepts')->nullable()->change();
            $table->string('period', 50)->nullable()->change();
            $table->string('period_type', 50)->nullable()->change();
            $table->string('geography', 100)->nullable()->change();
            $table->string('grain', 100)->nullable()->change();
            $table->string('format', 100)->nullable()->change();
            $table->string('units', 100)->nullable()->change();
            $table->string('currency_basis', 100)->nullable()->change();
            $table->string('vintage', 100)->nullable()->change();
            $table->timestamp('extracted_at')->nullable()->change();
            $table->string('contact')->nullable()->change();
            $table->string('provenance_uri', 2048)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // The nullable envelope columns must remain nullable because quarantine preserves incomplete attempts.
        Schema::table('source_submissions', function (Blueprint $table) {
            $table->dropForeign(['corrects_submission_id']);
            $table->dropForeign(['duplicate_of_id']);
            $table->dropColumn(['raw_metadata', 'corrects_submission_id', 'duplicate_of_id']);
        });
    }
};
