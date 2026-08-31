<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('application_instances', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('singleton_key')->default(1)->unique();
            $table->string('instance_id', 64)->unique();
            $table->char('country_code', 3)->unique();
            $table->string('instance_name')->nullable();
            $table->string('default_locale', 16)->default('en');
            $table->string('timezone', 64)->default('UTC');
            $table->char('currency_code', 3)->nullable();
            $table->unsignedTinyInteger('fiscal_year_start_month')->nullable();
            $table->timestamp('installed_at');
            $table->timestamps();
        });

        $countryTables = [
            'users', 'access_decisions', 'approval_works', 'authorization_events', 'canonical_sha_facts',
            'data_sources', 'derived_indicators', 'disclosure_clearances', 'indicator_contracts', 'reference_inputs',
            'release_supersessions', 'release_withdrawals', 'role_assignments', 'sha_accounts', 'simulator_results',
            'simulator_runs', 'source_authorization_grant_events', 'source_authorization_grants', 'source_decisions',
            'source_ingestion_pipelines', 'source_mapping_rules', 'source_owners', 'source_row_exclusions',
            'source_rows', 'source_submissions', 'staged_sources', 'statistical_release_packages',
        ];

        $hasExistingData = false;

        foreach ($countryTables as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'country_code')) {
                continue;
            }

            $countries = DB::table($table)
                ->whereNotNull('country_code')
                ->distinct()
                ->pluck('country_code')
                ->map(fn (mixed $country): string => strtoupper((string) $country))
                ->values();

            $hasExistingData = $hasExistingData || $countries->isNotEmpty();

            if ($countries->contains(fn (string $country): bool => $country !== 'ETH')) {
                throw new RuntimeException('Existing country-scoped data is not exclusively ETH; adoption was not performed.');
            }
        }

        if ($hasExistingData && ! DB::table('application_instances')->exists()) {
            DB::table('application_instances')->insert([
                'instance_id' => (string) Str::uuid(),
                'singleton_key' => 1,
                'country_code' => 'ETH',
                'instance_name' => 'Ethiopia Health Financing Data Hub',
                'default_locale' => 'en',
                'timezone' => 'UTC',
                'currency_code' => 'ETB',
                'installed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('application_instances');
    }
};
