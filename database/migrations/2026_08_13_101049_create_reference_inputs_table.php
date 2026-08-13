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
        Schema::create('reference_inputs', function (Blueprint $table) {
            $table->id();
            $table->uuid('reference_id')->unique();
            $table->string('country_code', 2)->index();
            $table->string('series_key', 150);
            $table->string('label', 255);
            $table->string('source_name', 255);
            $table->string('source_path', 500);
            $table->string('vintage', 100);
            $table->string('period', 100);
            $table->decimal('value', 24, 8);
            $table->string('unit', 100);
            $table->string('currency_basis', 100)->nullable();
            $table->string('data_type', 30);
            $table->string('checksum', 128);
            $table->json('lineage');
            $table->json('approval_context')->nullable();
            $table->string('status', 20)->index();
            $table->string('version', 50);
            $table->foreignId('created_by_user_id')->constrained('users');
            $table->foreignId('reviewer_user_id')->nullable()->constrained('users');
            $table->foreignId('approver_user_id')->nullable()->constrained('users');
            $table->foreignId('approval_work_id')->nullable()->constrained('approval_works');
            $table->string('release_context', 100);
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->unique(['country_code', 'series_key', 'period', 'version']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reference_inputs');
    }
};
