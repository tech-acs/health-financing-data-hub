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
        Schema::create('release_package_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('statistical_release_package_id')->constrained();
            $table->string('output_type', 30);
            $table->foreignId('sha_account_id')->nullable()->constrained('sha_accounts');
            $table->foreignId('derived_indicator_id')->nullable()->constrained('derived_indicators');
            $table->string('output_code', 100);
            $table->string('output_version', 100);
            $table->string('period', 100);
            $table->string('geography', 100);
            $table->json('lineage');
            $table->unique(['statistical_release_package_id', 'output_type', 'output_code', 'output_version']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('release_package_items');
    }
};
