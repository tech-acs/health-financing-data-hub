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
        Schema::table('source_authorization_grants', function (Blueprint $table) {
            $table->boolean('source_wide')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('source_authorization_grants', function (Blueprint $table) {
            $table->dropColumn('source_wide');
        });
    }
};
