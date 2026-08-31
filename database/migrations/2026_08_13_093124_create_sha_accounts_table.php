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
        Schema::create('sha_accounts', function (Blueprint $table) {
            $table->id();
            $table->uuid('account_id')->unique();
            $table->string('country_code', 3)->index();
            $table->unsignedBigInteger('accounting_round_id')->nullable()->index();
            $table->string('period', 50);
            $table->string('geography', 100);
            $table->string('version', 50);
            $table->string('status', 20)->index();
            $table->string('method_version', 100);
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewer_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approver_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->json('source_lineage');
            $table->json('mapping_lineage');
            $table->foreignId('approval_work_id')->nullable()->constrained()->restrictOnDelete();
            $table->boolean('is_partial')->default(false);
            $table->json('partial_scope')->nullable();
            $table->text('limitations')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['country_code', 'period', 'geography', 'version']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sha_accounts');
    }
};
