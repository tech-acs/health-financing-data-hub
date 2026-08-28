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
        Schema::table('accounting_rounds', function (Blueprint $table) {
            $table->text('purpose')->nullable()->after('description');
            $table->text('analytical_scope')->nullable()->after('purpose');
            $table->string('methodology_version', 100)->nullable()->after('analytical_scope');
            $table->string('reporting_currency', 3)->nullable()->after('methodology_version');
            $table->string('currency_basis', 50)->nullable()->after('reporting_currency');
            $table->text('exchange_rate_basis')->nullable()->after('currency_basis');
            $table->json('classification_versions')->nullable()->after('exchange_rate_basis');
            $table->text('assumptions')->nullable()->after('classification_versions');
            $table->text('limitations')->nullable()->after('assumptions');
            $table->text('preparation_notes')->nullable()->after('limitations');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('accounting_rounds', function (Blueprint $table) {
            $table->dropColumn([
                'purpose', 'analytical_scope', 'methodology_version', 'reporting_currency',
                'currency_basis', 'exchange_rate_basis', 'classification_versions',
                'assumptions', 'limitations', 'preparation_notes',
            ]);
        });
    }
};
