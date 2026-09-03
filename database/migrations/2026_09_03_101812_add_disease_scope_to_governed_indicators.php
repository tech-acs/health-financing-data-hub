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
        Schema::table('indicator_contracts', function (Blueprint $table): void {
            $table->string('disease_applicability', 20)->default('none')->after('period');
            $table->string('disease_classification_version', 50)->nullable()->after('disease_applicability');
            $table->string('disease_aggregation', 30)->nullable()->after('disease_classification_version');
            $table->json('disease_scope')->nullable()->after('disease_aggregation');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('indicator_contracts', function (Blueprint $table): void {
            $table->dropColumn(['disease_applicability', 'disease_classification_version', 'disease_aggregation', 'disease_scope']);
        });
    }
};
