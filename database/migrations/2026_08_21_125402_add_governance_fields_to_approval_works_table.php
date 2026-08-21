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
        Schema::table('approval_works', function (Blueprint $table): void {
            $table->string('subject_type')->nullable()->after('owner_id');
            $table->unsignedBigInteger('subject_id')->nullable()->after('subject_type');
            $table->string('action', 100)->nullable()->after('subject_id');
            $table->string('status', 20)->default('PENDING')->after('action');
            $table->unsignedBigInteger('submitted_by_user_id')->nullable()->after('status');
            $table->unsignedBigInteger('decided_by_user_id')->nullable()->after('submitted_by_user_id');
            $table->timestamp('decided_at')->nullable()->after('decided_by_user_id');
            $table->text('decision_reason')->nullable()->after('decided_at');
            $table->index(['country_code', 'status', 'action']);
            $table->index(['subject_type', 'subject_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('approval_works', function (Blueprint $table): void {
            $table->dropIndex(['country_code', 'status', 'action']);
            $table->dropIndex(['subject_type', 'subject_id']);
            $table->dropColumn([
                'subject_type', 'subject_id', 'action', 'status', 'submitted_by_user_id',
                'decided_by_user_id', 'decided_at', 'decision_reason',
            ]);
        });
    }
};
