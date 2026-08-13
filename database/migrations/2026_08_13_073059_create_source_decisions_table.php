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
        Schema::create('source_decisions', function (Blueprint $table) {
            $table->id();
            $table->uuid('decision_id')->unique();
            $table->string('country_code', 3)->index();
            $table->string('concept', 255);
            $table->string('period', 50);
            $table->string('geography', 100);
            $table->string('grain', 100);
            $table->string('status', 20)->index();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewer_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approver_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approval_work_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('selected_staged_source_id')->nullable()->constrained('staged_sources')->restrictOnDelete();
            $table->string('version', 50);
            $table->string('discrepancy_type', 50);
            $table->text('decision_notes')->nullable();
            $table->text('limitations')->nullable();
            $table->text('dissent')->nullable();
            $table->text('blocked_reason')->nullable();
            $table->string('release_context', 100)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['country_code', 'concept', 'period', 'geography', 'grain']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('source_decisions');
    }
};
