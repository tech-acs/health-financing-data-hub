<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reporting_periods', function (Blueprint $table): void {
            $table->boolean('is_active')->default(true)->after('ends_on');
            $table->unique(['country_code', 'label']);
        });
    }

    public function down(): void
    {
        Schema::table('reporting_periods', function (Blueprint $table): void {
            $table->dropUnique('reporting_periods_country_code_label_unique');
            $table->dropColumn('is_active');
        });
    }
};
