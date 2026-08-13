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
        Schema::create('release_withdrawals', function (Blueprint $table) {
            $table->id();
            $table->uuid('withdrawal_id')->unique();
            $table->foreignId('package_id')->constrained('statistical_release_packages');
            $table->string('country_code', 3)->index();
            $table->string('reference_period', 100);
            $table->text('reason');
            $table->json('scope');
            $table->json('manifest');
            $table->json('affected_dependencies');
            $table->foreignId('reviewer_user_id')->constrained('users');
            $table->foreignId('approver_user_id')->constrained('users');
            $table->timestamp('effective_at');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('release_withdrawals');
    }
};
