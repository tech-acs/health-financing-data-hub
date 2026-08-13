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
        Schema::create('source_replays', function (Blueprint $table) {
            $table->id();
            $table->uuid('replay_id')->unique();
            $table->foreignId('staged_source_id')->constrained()->restrictOnDelete();
            $table->foreignId('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 20)->index();
            $table->json('version_bundle');
            $table->json('authorization_snapshot')->nullable();
            $table->string('input_checksum', 64);
            $table->string('output_checksum', 64)->nullable();
            $table->text('blocked_reason')->nullable();
            $table->text('failure_details')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['staged_source_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('source_replays');
    }
};
