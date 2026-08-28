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
        Schema::table('source_decisions', function (Blueprint $table) {
            $table->foreignId('accounting_round_id')->nullable()->after('country_code')->constrained('accounting_rounds')->restrictOnDelete()->index();
        });

        Schema::table('sha_accounts', function (Blueprint $table) {
            $table->foreignId('accounting_round_id')->nullable()->after('country_code')->constrained('accounting_rounds')->restrictOnDelete()->index();
        });

        Schema::table('sha_account_rows', function (Blueprint $table) {
            $table->foreignId('source_decision_id')->nullable()->after('canonical_sha_fact_id')->constrained('source_decisions')->restrictOnDelete()->index();
        });

        Schema::table('derived_indicators', function (Blueprint $table) {
            $table->foreignId('accounting_round_id')->nullable()->after('country_code')->constrained('accounting_rounds')->restrictOnDelete()->index();
        });

        Schema::table('statistical_release_packages', function (Blueprint $table) {
            $table->foreignId('accounting_round_id')->nullable()->after('country_code')->constrained('accounting_rounds')->restrictOnDelete()->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('statistical_release_packages', fn (Blueprint $table) => $table->dropConstrainedForeignId('accounting_round_id'));
        Schema::table('derived_indicators', fn (Blueprint $table) => $table->dropConstrainedForeignId('accounting_round_id'));
        Schema::table('sha_account_rows', fn (Blueprint $table) => $table->dropConstrainedForeignId('source_decision_id'));
        Schema::table('sha_accounts', fn (Blueprint $table) => $table->dropConstrainedForeignId('accounting_round_id'));
        Schema::table('source_decisions', fn (Blueprint $table) => $table->dropConstrainedForeignId('accounting_round_id'));
    }
};
