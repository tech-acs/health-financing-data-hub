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
        Schema::table('release_package_items', function (Blueprint $table): void {
            $table->string('disease_code', 50)->nullable()->after('geography');
            $table->string('disease_classification_version', 50)->nullable()->after('disease_code');
            $table->index(['disease_classification_version', 'disease_code']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('release_package_items', function (Blueprint $table): void {
            $table->dropIndex(['disease_classification_version', 'disease_code']);
            $table->dropColumn(['disease_code', 'disease_classification_version']);
        });
    }
};
