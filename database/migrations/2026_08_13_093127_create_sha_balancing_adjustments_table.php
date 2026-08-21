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
        Schema::create('sha_balancing_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sha_account_id')->constrained()->cascadeOnDelete();
            $table->decimal('value', 24, 8);
            $table->string('method', 255);
            $table->text('assumptions');
            $table->string('reliability', 100);
            $table->string('status', 20)->index();
            $table->foreignId('reviewer_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('approver_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approval_work_id')->nullable()->constrained()->restrictOnDelete();
            $table->json('lineage');
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::table('sha_account_rows', function (Blueprint $table) {
            $table->foreign('sha_balancing_adjustment_id')
                ->references('id')
                ->on('sha_balancing_adjustments')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sha_account_rows', function (Blueprint $table) {
            $table->dropForeign(['sha_balancing_adjustment_id']);
        });

        Schema::dropIfExists('sha_balancing_adjustments');
    }
};
