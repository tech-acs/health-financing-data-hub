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
        Schema::create('processing_workflows', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 3)->index();
            $table->string('name');
            $table->unsignedInteger('version');
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->json('inputs');
            $table->json('steps');
            $table->json('outputs');
            $table->unique(['country_code', 'name', 'version']);
            $table->timestamps();
        });
        Schema::create('processing_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('processing_workflow_id')->constrained()->restrictOnDelete();
            $table->foreignId('executed_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('country_code', 3)->index();
            $table->string('status');
            $table->json('configuration');
            $table->json('inputs');
            $table->json('parameters');
            $table->json('processor_versions');
            $table->json('results');
            $table->json('findings');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('processing_runs');
        Schema::dropIfExists('processing_workflows');
    }
};
