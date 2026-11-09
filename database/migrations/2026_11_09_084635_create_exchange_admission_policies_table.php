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
        Schema::create('exchange_admission_policies', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 3)->index();
            $table->string('dataset_key', 100);
            $table->boolean('requires_review');
            $table->foreignId('configured_by_user_id')->constrained('users')->restrictOnDelete();
            $table->unique(['country_code', 'dataset_key']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('exchange_admission_policies');
    }
};
