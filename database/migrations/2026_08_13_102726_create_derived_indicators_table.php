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
        Schema::create('derived_indicators', function (Blueprint $table) {
            $table->id();
            $table->uuid('derived_indicator_id')->unique();
            $table->string('country_code', 3)->index();
            $table->unsignedBigInteger('accounting_round_id')->nullable()->index();
            $table->foreignId('indicator_contract_id')->constrained();
            $table->string('contract_version', 50);
            $table->string('code', 100)->index();
            $table->string('result_version', 50);
            $table->string('period', 100)->index();
            $table->string('geography', 100);
            $table->decimal('value', 30, 12);
            $table->text('unrounded_value');
            $table->decimal('display_value', 24, 6);
            $table->unsignedTinyInteger('display_precision')->default(2);
            $table->string('unit', 100);
            $table->string('data_type', 30);
            $table->boolean('is_restricted')->default(false)->index();
            $table->string('restricted_artifact_type', 50)->nullable();
            $table->unsignedBigInteger('restricted_artifact_id')->nullable();
            $table->index(['restricted_artifact_type', 'restricted_artifact_id']);
            $table->decimal('numerator_value', 30, 12)->nullable();
            $table->string('numerator_unit', 100)->nullable();
            $table->decimal('denominator_value', 30, 12)->nullable();
            $table->string('denominator_unit', 100)->nullable();
            $table->string('quality_status', 20);
            $table->json('limitations')->nullable();
            $table->json('lineage');
            $table->json('dependency_manifest');
            $table->text('calculation_method');
            $table->foreignId('calculated_by_user_id')->constrained('users');
            $table->unique(['indicator_contract_id', 'period', 'geography', 'result_version']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('derived_indicators');
    }
};
