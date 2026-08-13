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
        Schema::table('statistical_release_packages', function (Blueprint $table) {
            $table->foreignId('superseded_by_id')->nullable()->constrained('statistical_release_packages');
            $table->timestamp('withdrawn_at')->nullable();
            $table->text('withdrawal_reason')->nullable();
            $table->json('withdrawal_scope')->nullable();
            $table->json('affected_dependencies')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('statistical_release_packages', function (Blueprint $table) {
            $table->dropForeign(['superseded_by_id']);
            $table->dropColumn(['superseded_by_id', 'withdrawn_at', 'withdrawal_reason', 'withdrawal_scope', 'affected_dependencies']);
        });
    }
};
