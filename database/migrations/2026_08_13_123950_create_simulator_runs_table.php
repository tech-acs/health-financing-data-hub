<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('simulator_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('run_id')->unique();
            $table->string('country_code', 3)->index();
            $table->foreignId('statistical_release_package_id')->constrained();
            $table->uuid('baseline_package_id');
            $table->string('baseline_version', 100);
            $table->json('baseline_manifest');
            $table->json('selected_cells');
            $table->json('external_inputs');
            $table->json('parameters');
            $table->string('model_version', 100);
            $table->string('calibration_version', 100);
            $table->string('horizon', 100);
            $table->string('contract_version', 100);
            $table->string('environment', 255);
            $table->string('bundle_fingerprint', 64)->index();
            $table->string('status', 20)->index();
            $table->string('failure_code', 100)->nullable();
            $table->text('failure_reason')->nullable();
            $table->json('failure_details')->nullable();
            $table->foreignId('submitted_by_user_id')->constrained('users');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['country_code', 'submitted_by_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('simulator_runs');
    }
};
