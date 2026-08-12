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
        Schema::create('authorization_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_type', 50);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('target_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('role_assignment_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('approval_work_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('country_code', 3)->nullable()->index();
            $table->string('role', 50)->nullable();
            $table->json('actions')->nullable();
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_until')->nullable();
            $table->text('reason')->nullable();
            $table->string('work_type', 50)->nullable();
            $table->string('action', 100)->nullable();
            $table->foreignId('subject_owner_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('decision', 20)->nullable();
            $table->string('release_context')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('authorization_events');
    }
};
