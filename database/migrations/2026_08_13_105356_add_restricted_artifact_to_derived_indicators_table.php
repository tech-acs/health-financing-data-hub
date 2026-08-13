<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('derived_indicators', function (Blueprint $table): void {
            $table->string('restricted_artifact_type', 50)->nullable()->after('is_restricted');
            $table->unsignedBigInteger('restricted_artifact_id')->nullable()->after('restricted_artifact_type');
            $table->index(['restricted_artifact_type', 'restricted_artifact_id']);
        });
    }

    public function down(): void
    {
        Schema::table('derived_indicators', function (Blueprint $table): void {
            $table->dropIndex(['restricted_artifact_type', 'restricted_artifact_id']);
            $table->dropColumn(['restricted_artifact_type', 'restricted_artifact_id']);
        });
    }
};
