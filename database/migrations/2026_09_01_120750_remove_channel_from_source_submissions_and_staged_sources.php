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
        Schema::table('source_submissions', fn (Blueprint $table) => $table->dropColumn('channel'));
        Schema::table('source_submissions', fn (Blueprint $table) => $table->dropColumn('external_reference'));
        Schema::table('staged_sources', fn (Blueprint $table) => $table->dropColumn('channel'));
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('source_submissions', fn (Blueprint $table) => $table->string('channel', 40)->default('file'));
        Schema::table('source_submissions', fn (Blueprint $table) => $table->string('external_reference', 2048)->nullable());
        Schema::table('staged_sources', fn (Blueprint $table) => $table->string('channel', 40)->default('file'));
    }
};
