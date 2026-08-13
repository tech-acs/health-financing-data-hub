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
        Schema::table('sha_accounts', function (Blueprint $table) {
            $table->foreignId('approval_work_id')->nullable()->constrained()->restrictOnDelete();
            $table->boolean('is_partial')->default(false);
            $table->json('partial_scope')->nullable();
            $table->text('limitations')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('decided_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sha_accounts', function (Blueprint $table) {
            //
        });
    }
};
