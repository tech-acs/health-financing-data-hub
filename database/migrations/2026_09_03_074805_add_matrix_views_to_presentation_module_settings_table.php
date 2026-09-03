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
        Schema::table('presentation_module_settings', function (Blueprint $table): void {
            $table->json('matrix_views')->nullable()->after('featured_indicator_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('presentation_module_settings', function (Blueprint $table): void {
            $table->dropColumn('matrix_views');
        });
    }
};
