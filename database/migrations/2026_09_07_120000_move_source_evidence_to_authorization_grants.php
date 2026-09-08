<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('source_authorization_grants', function (Blueprint $table): void {
            $table->string('evidence_reference', 2048)->nullable()->after('data_usage_terms');
        });

        Schema::table('source_owners', function (Blueprint $table): void {
            $table->dropColumn(['provenance_uri', 'evidence_reference']);
        });
    }

    public function down(): void
    {
        Schema::table('source_owners', function (Blueprint $table): void {
            $table->string('provenance_uri', 2048)->nullable();
            $table->string('evidence_reference')->nullable();
        });

        Schema::table('source_authorization_grants', function (Blueprint $table): void {
            $table->dropColumn('evidence_reference');
        });
    }
};
