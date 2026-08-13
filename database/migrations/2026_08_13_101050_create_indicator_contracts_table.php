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
        Schema::create('indicator_contracts', function (Blueprint $table) {
            $table->id();
            $table->uuid('contract_id')->unique();
            $table->string('country_code', 2)->index();
            $table->string('code', 100);
            $table->string('version', 50);
            $table->string('title', 255);
            $table->string('domain', 100);
            $table->text('definition');
            $table->text('numerator');
            $table->text('denominator');
            $table->string('unit', 100);
            $table->string('period', 100);
            $table->string('source_path', 500);
            $table->text('calculation_method');
            $table->json('quality_rules');
            $table->json('limitations')->nullable();
            $table->string('status', 20)->index();
            $table->foreignId('created_by_user_id')->constrained('users');
            $table->foreignId('reviewer_user_id')->nullable()->constrained('users');
            $table->foreignId('approver_user_id')->nullable()->constrained('users');
            $table->foreignId('approval_work_id')->nullable()->constrained('approval_works');
            $table->string('release_context', 100);
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->foreignId('supersedes_id')->nullable()->constrained('indicator_contracts');
            $table->unique(['country_code', 'code', 'version']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('indicator_contracts');
    }
};
