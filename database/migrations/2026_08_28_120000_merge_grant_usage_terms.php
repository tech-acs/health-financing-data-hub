<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('source_authorization_grants', function (Blueprint $table): void {
            $table->text('data_usage_terms')->nullable()->after('operations');
            $table->dropColumn(['retention_terms', 'reuse_terms', 'publication_terms']);
        });

        Schema::table('staged_sources', function (Blueprint $table): void {
            $table->renameColumn('retention_terms', 'data_usage_terms');
        });
    }

    public function down(): void
    {
        Schema::table('staged_sources', function (Blueprint $table): void {
            $table->renameColumn('data_usage_terms', 'retention_terms');
        });

        Schema::table('source_authorization_grants', function (Blueprint $table): void {
            $table->text('retention_terms')->nullable();
            $table->text('reuse_terms')->nullable();
            $table->text('publication_terms')->nullable();
            $table->dropColumn('data_usage_terms');
        });
    }
};
