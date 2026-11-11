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
        Schema::table('source_authorization_withdrawals', function (Blueprint $table) {
            $table->string('retention_status', 30)->nullable();
            $table->foreignId('retention_reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('retention_reviewed_at')->nullable();
            $table->text('retention_review_note')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('source_authorization_withdrawals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('retention_reviewed_by_user_id');
            $table->dropColumn(['retention_status', 'retention_reviewed_at', 'retention_review_note']);
        });
    }
};
