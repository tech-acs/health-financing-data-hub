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
        Schema::create('accounting_rounds', function (Blueprint $table) {
            $table->id();
            $table->uuid('round_id')->unique();
            $table->string('country_code', 3)->index();
            $table->string('name', 255);
            $table->text('description')->nullable();
            $table->text('purpose')->nullable();
            $table->text('analytical_scope')->nullable();
            $table->string('methodology_version', 100)->nullable();
            $table->string('reporting_currency', 3)->nullable();
            $table->string('currency_basis', 50)->nullable();
            $table->text('exchange_rate_basis')->nullable();
            $table->json('classification_versions')->nullable();
            $table->text('assumptions')->nullable();
            $table->text('limitations')->nullable();
            $table->text('preparation_notes')->nullable();
            $table->string('status', 20)->index();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['country_code', 'name']);
        });

        Schema::create('accounting_round_reporting_period', function (Blueprint $table) {
            $table->id();
            $table->foreignId('accounting_round_id')->constrained('accounting_rounds')->cascadeOnDelete();
            $table->foreignId('reporting_period_id')->constrained('reporting_periods')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['accounting_round_id', 'reporting_period_id']);
            $table->index(['reporting_period_id', 'accounting_round_id']);
        });

        Schema::table('source_decisions', function (Blueprint $table): void {
            $table->foreign('accounting_round_id')->references('id')->on('accounting_rounds')->restrictOnDelete();
        });
        Schema::table('sha_accounts', function (Blueprint $table): void {
            $table->foreign('accounting_round_id')->references('id')->on('accounting_rounds')->restrictOnDelete();
        });
        Schema::table('derived_indicators', function (Blueprint $table): void {
            $table->foreign('accounting_round_id')->references('id')->on('accounting_rounds')->restrictOnDelete();
        });
        Schema::table('statistical_release_packages', function (Blueprint $table): void {
            $table->foreign('accounting_round_id')->references('id')->on('accounting_rounds')->restrictOnDelete();
        });

        if (in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS statistical_release_packages_one_current_per_period');
            DB::statement('CREATE UNIQUE INDEX statistical_release_packages_one_current_per_period ON statistical_release_packages (country_code, reference_period) WHERE is_current = 1');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounting_round_reporting_period');
        Schema::dropIfExists('accounting_rounds');
    }
};
