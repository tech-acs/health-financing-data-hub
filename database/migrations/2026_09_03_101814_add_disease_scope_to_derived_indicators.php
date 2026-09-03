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
        Schema::table('derived_indicators', function (Blueprint $table): void {
            $table->string('disease_code', 50)->nullable()->after('geography');
            $table->string('disease_classification_version', 50)->nullable()->after('disease_code');
            $table->dropUnique(['indicator_contract_id', 'period', 'geography', 'result_version']);
            $table->unique(['indicator_contract_id', 'period', 'geography', 'disease_code', 'result_version']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('derived_indicators', function (Blueprint $table): void {
            $table->dropUnique(['indicator_contract_id', 'period', 'geography', 'disease_code', 'result_version']);
            $table->unique(['indicator_contract_id', 'period', 'geography', 'result_version']);
            $table->dropColumn(['disease_code', 'disease_classification_version']);
        });
    }
};
