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
        Schema::create('sha_reconciliation_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sha_account_id')->constrained()->cascadeOnDelete();
            $table->string('check_type', 100);
            $table->decimal('expected_value', 24, 8)->nullable();
            $table->decimal('actual_value', 24, 8)->nullable();
            $table->decimal('difference', 24, 8)->nullable();
            $table->string('status', 20);
            $table->json('details')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sha_reconciliation_checks');
    }
};
