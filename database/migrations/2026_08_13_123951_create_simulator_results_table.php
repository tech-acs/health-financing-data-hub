<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('simulator_results', function (Blueprint $table) {
            $table->id();
            $table->uuid('result_id')->unique();
            $table->foreignId('simulator_run_id')->constrained()->cascadeOnDelete();
            $table->string('country_code', 3)->index();
            $table->string('result_version', 100);
            $table->string('data_type', 20)->default('MODELED');
            $table->string('value_type', 20)->default('PROJECTED');
            $table->json('payload');
            $table->json('lineage');
            $table->unique(['simulator_run_id', 'result_version']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('simulator_results');
    }
};
