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
        Schema::table('presentation_module_settings', function (Blueprint $table) {
            $table->foreignId('featured_indicator_id')->nullable()->after('view_permission')->constrained('derived_indicators')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('presentation_module_settings', function (Blueprint $table) {
            $table->dropForeign(['featured_indicator_id']);
            $table->dropColumn('featured_indicator_id');
        });
    }
};
