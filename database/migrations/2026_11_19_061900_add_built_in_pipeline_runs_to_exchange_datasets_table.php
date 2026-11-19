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
        Schema::table('exchange_datasets', function (Blueprint $table) {
            $table->foreignId('processing_run_id')->nullable()->change();
            $table->foreignId('built_in_pipeline_run_id')->nullable()->unique()->constrained()->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('exchange_datasets')->whereNotNull('built_in_pipeline_run_id')->exists()) {
            throw new LogicException('Cannot roll back while built-in admitted datasets exist.');
        }

        Schema::table('exchange_datasets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('built_in_pipeline_run_id');
            $table->foreignId('processing_run_id')->nullable(false)->change();
        });
    }
};
