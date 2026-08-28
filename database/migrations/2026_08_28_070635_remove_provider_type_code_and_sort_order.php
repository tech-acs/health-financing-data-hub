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
        Schema::table('source_owner_types', function (Blueprint $table): void {
            $table->dropUnique('source_owner_types_code_unique');
            $table->dropColumn(['code', 'sort_order']);
            $table->unique('name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('source_owner_types', function (Blueprint $table): void {
            $table->dropUnique('source_owner_types_name_unique');
            $table->string('code', 100)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
        });
    }
};
