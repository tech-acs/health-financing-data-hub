<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
            $table->foreignId('source_authorization_grant_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_owner_id')->constrained()->restrictOnDelete();
            $table->foreignId('submitted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('country_code', 3)->index();
            $table->string('channel', 40);
            $table->string('status', 20)->index();
            $table->string('publisher', 255);
            $table->string('source_name', 255);
            $table->string('source_system', 255);
            $table->json('concepts');
            $table->string('period', 50);
            $table->string('period_type', 50);
            $table->string('geography', 100);
            $table->string('grain', 100);
            $table->string('format', 100);
            $table->string('units', 100);
            $table->string('currency_basis', 100);
            $table->string('vintage', 100);
            $table->timestamp('extracted_at');
            $table->timestamp('submitted_at');
            $table->string('contact', 255);
            $table->string('provenance_uri', 2048);
            $table->string('external_reference', 2048)->nullable();
            $table->string('file_path', 2048)->nullable();
            $table->string('original_filename', 255)->nullable();
            $table->string('checksum', 64)->nullable()->index();
            $table->json('findings')->nullable();
            $table->timestamps();

            $table->index(['source_authorization_grant_id', 'status']);
            $table->index(['submitted_by_user_id', 'created_at']);
        });

        DB::statement("CREATE TRIGGER source_submissions_immutable_update BEFORE UPDATE ON source_submissions BEGIN SELECT RAISE(ABORT, 'Source submissions are immutable.'); END");
        DB::statement("CREATE TRIGGER source_submissions_immutable_delete BEFORE DELETE ON source_submissions BEGIN SELECT RAISE(ABORT, 'Source submissions are immutable.'); END");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS source_submissions_immutable_update');
        DB::statement('DROP TRIGGER IF EXISTS source_submissions_immutable_delete');
        Schema::dropIfExists('source_submissions');
    }
};
