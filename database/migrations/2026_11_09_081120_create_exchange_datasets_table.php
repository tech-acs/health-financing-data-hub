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
        Schema::table('processing_workflows', function (Blueprint $table) {
            $table->json('exchange')->nullable();
        });
        Schema::create('exchange_datasets', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 3)->index();
            $table->foreignId('processing_run_id')->constrained()->restrictOnDelete();
            $table->string('output_name');
            $table->json('metadata');
            $table->json('records');
            $table->unique(['processing_run_id', 'output_name']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('exchange_datasets');
        Schema::table('processing_workflows', function (Blueprint $table) {
            $table->dropColumn('exchange');
        });
    }
};
