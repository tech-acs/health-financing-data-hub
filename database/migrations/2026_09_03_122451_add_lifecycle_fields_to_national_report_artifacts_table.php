<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('national_report_artifacts', function (Blueprint $table): void {
            $table->foreignId('approval_work_id')->nullable()->constrained('approval_works')->nullOnDelete()->after('created_by_user_id');
            $table->foreignId('published_by_user_id')->nullable()->constrained('users')->nullOnDelete()->after('approval_work_id');
            $table->foreignId('withdrawn_by_user_id')->nullable()->constrained('users')->nullOnDelete()->after('published_by_user_id');
            $table->timestamp('published_at')->nullable()->after('generated_at');
            $table->timestamp('withdrawn_at')->nullable()->after('published_at');
        });
        DB::table('national_report_artifacts')->where('status', 'GENERATED')->update(['status' => 'DRAFT']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('national_report_artifacts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('approval_work_id');
            $table->dropConstrainedForeignId('published_by_user_id');
            $table->dropConstrainedForeignId('withdrawn_by_user_id');
            $table->dropColumn(['published_at', 'withdrawn_at']);
        });
    }
};
