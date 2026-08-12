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
        Schema::create('role_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('assigned_by_user_id')->constrained('users');
            $table->foreignId('delegated_from_id')->nullable()->constrained('role_assignments')->nullOnDelete();
            $table->string('country_code', 3)->index();
            $table->string('role', 50);
            $table->json('actions');
            $table->timestamp('effective_from');
            $table->timestamp('effective_until')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->text('reason');
            $table->string('release_context')->nullable();
            $table->index(['user_id', 'country_code', 'role', 'revoked_at', 'effective_from']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('role_assignments');
    }
};
