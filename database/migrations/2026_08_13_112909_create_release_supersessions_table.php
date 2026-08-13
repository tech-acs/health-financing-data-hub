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
        Schema::create('release_supersessions', function (Blueprint $table) {
            $table->id();
            $table->uuid('supersession_id')->unique();
            $table->foreignId('superseded_package_id')->constrained('statistical_release_packages');
            $table->foreignId('replacement_package_id')->constrained('statistical_release_packages');
            $table->string('country_code', 3)->index();
            $table->string('reference_period', 100);
            $table->text('reason');
            $table->json('affected_scope');
            $table->json('old_manifest');
            $table->json('new_manifest');
            $table->json('impact');
            $table->json('affected_dependencies');
            $table->foreignId('reviewer_user_id')->constrained('users');
            $table->foreignId('approver_user_id')->nullable()->constrained('users');
            $table->timestamp('effective_at');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('release_supersessions');
    }
};
