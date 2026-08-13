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
        Schema::create('indicator_contract_dependencies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('indicator_contract_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sha_account_id')->nullable()->constrained('sha_accounts');
            $table->foreignId('reference_input_id')->nullable()->constrained('reference_inputs');
            $table->string('dependency_type', 30);
            $table->string('dependency_role', 30);
            $table->string('version_snapshot', 100);
            $table->boolean('required')->default(true);
            $table->json('lineage')->nullable();
            $table->index(['indicator_contract_id', 'dependency_role']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('indicator_contract_dependencies');
    }
};
