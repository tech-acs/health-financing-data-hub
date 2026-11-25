<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('built_in_pipeline_runs', function (Blueprint $table): void {
            $table->foreignId('tabular_preparation_revision_id')->nullable()->constrained();
            $table->json('runtime')->nullable();
            $table->json('statistics')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('deadline_at')->nullable()->index();
            $table->timestamp('completed_at')->nullable();
            $table->index(['pipeline', 'status', 'executed_by_user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('built_in_pipeline_runs', function (Blueprint $table): void {
            $table->dropForeign(['tabular_preparation_revision_id']);
            $table->dropIndex(['pipeline', 'status', 'executed_by_user_id']);
            $table->dropIndex(['deadline_at']);
            $table->dropColumn(['tabular_preparation_revision_id', 'runtime', 'statistics', 'started_at', 'deadline_at', 'completed_at']);
        });
    }
};
