<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('data_grains');

        if (Schema::hasTable('source_decisions') && Schema::hasColumn('source_decisions', 'grain')) {
            Schema::table('source_decisions', function (Blueprint $table): void {
                $table->dropIndex('source_decisions_country_code_concept_period_geography_grain_index');
            });
        }
        if (Schema::hasTable('canonical_sha_facts') && Schema::hasColumn('canonical_sha_facts', 'grain')) {
            Schema::table('canonical_sha_facts', function (Blueprint $table): void {
                $table->dropIndex('canonical_sha_facts_country_code_period_geography_grain_index');
            });
        }
        if (Schema::hasTable('sha_accounts') && Schema::hasColumn('sha_accounts', 'grain')) {
            Schema::table('sha_accounts', function (Blueprint $table): void {
                $table->dropUnique('sha_accounts_country_code_period_geography_grain_version_unique');
            });
        }

        foreach (['source_authorization_grants', 'source_submissions', 'source_rows', 'canonical_sha_facts', 'source_decisions', 'sha_accounts'] as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'grain')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn('grain');
            });
        }
    }

    public function down(): void
    {
        // The redundant concept is intentionally not restored.
    }
};
