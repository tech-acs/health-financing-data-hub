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
        Schema::table('exchange_admission_reviews', function (Blueprint $table) {
            $table->foreignId('processing_run_id')->nullable()->change();
            $table->foreignId('built_in_pipeline_run_id')->nullable()->unique()->constrained('built_in_pipeline_runs')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('exchange_admission_reviews', function (Blueprint $table) {
            $table->dropConstrainedForeignId('built_in_pipeline_run_id');
            $table->foreignId('processing_run_id')->nullable(false)->change();
        });
    }
};
