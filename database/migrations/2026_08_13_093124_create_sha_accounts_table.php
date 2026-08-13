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
        Schema::create('sha_accounts', function (Blueprint $table) {
            $table->id();
            $table->uuid('account_id')->unique();
            $table->string('country_code', 3)->index();
            $table->string('period', 50);
            $table->string('geography', 100);
            $table->string('grain', 100);
            $table->string('version', 50);
            $table->string('status', 20)->index();
            $table->string('method_version', 100);
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewer_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approver_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->json('source_lineage');
            $table->json('mapping_lineage');
            $table->timestamps();

            $table->unique(['country_code', 'period', 'geography', 'grain', 'version']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sha_accounts');
    }
};
