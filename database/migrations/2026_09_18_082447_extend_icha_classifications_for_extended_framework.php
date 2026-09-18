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
        Schema::table('icha_classifications', function (Blueprint $table): void {
            $table->string('dimension', 30)->change();
            $table->string('framework_role', 20)->default('EXTENDED')->index();
            $table->string('classification_group', 50)->nullable()->index();
            $table->unsignedSmallInteger('sort_order')->default(100);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('icha_classifications', function (Blueprint $table): void {
            $table->dropIndex(['framework_role']);
            $table->dropIndex(['classification_group']);
            $table->dropColumn(['framework_role', 'classification_group', 'sort_order']);
            $table->string('dimension', 2)->change();
        });
    }
};
