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
        Schema::table('indicator_contracts', function (Blueprint $table) {
            $table->string('geography_applicability', 30)->default('national_only');
            $table->json('geography_levels')->nullable();
            $table->string('geography_aggregation', 30)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('indicator_contracts', function (Blueprint $table) {
            $table->dropColumn(['geography_applicability', 'geography_levels', 'geography_aggregation']);
        });
    }
};
