<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staged_sources', function (Blueprint $table) {
            $table->id();
            $table->uuid('staged_source_id')->unique();
            $table->foreignId('source_submission_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('source_authorization_grant_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_owner_id')->constrained()->restrictOnDelete();
            $table->string('country_code', 3)->index();
            $table->string('checksum', 64)->index();
            $table->unsignedBigInteger('byte_size')->nullable();
            $table->string('storage_disk', 100)->nullable();
            $table->string('file_path', 2048)->nullable();
            $table->longText('payload_content')->nullable();
            $table->string('original_filename', 255)->nullable();
            $table->string('detected_mime', 255)->nullable();
            $table->string('channel', 40);
            $table->string('schema_version', 100);
            $table->string('adapter_name', 100);
            $table->string('adapter_version', 50);
            $table->string('parser_version', 100);
            $table->string('validation_version', 100);
            $table->string('code_list_version', 100);
            $table->string('cross_walk_version', 100);
            $table->string('transformation_version', 100)->nullable();
            $table->timestamp('staged_at');
            $table->text('retention_terms')->nullable();
            $table->timestamp('retention_until')->nullable();
            $table->json('authorization_snapshot');
            $table->json('payload_manifest');
            $table->foreignId('correction_of_submission_id')->nullable()->constrained('source_submissions')->nullOnDelete();
            $table->timestamps();

            $table->index(['country_code', 'staged_at']);
            $table->index(['source_authorization_grant_id', 'staged_at']);
        });

        DB::statement("CREATE TRIGGER staged_sources_immutable_update BEFORE UPDATE ON staged_sources BEGIN SELECT RAISE(ABORT, 'Staged sources are immutable.'); END");
        DB::statement("CREATE TRIGGER staged_sources_immutable_delete BEFORE DELETE ON staged_sources BEGIN SELECT RAISE(ABORT, 'Staged sources are immutable.'); END");
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS staged_sources_immutable_update');
        DB::statement('DROP TRIGGER IF EXISTS staged_sources_immutable_delete');
        Schema::dropIfExists('staged_sources');
    }
};
