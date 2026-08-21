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
        Schema::create('source_authorization_grant_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_authorization_grant_id')->constrained()->restrictOnDelete();
            $table->foreignId('source_owner_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('country_code', 3)->index();
            $table->string('event_type', 50);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->text('reason')->nullable();
            $table->string('evidence_uri', 2048)->nullable();
            $table->foreignId('superseded_by_id')->nullable()->constrained('source_authorization_grants')->restrictOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('source_authorization_grant_events');
    }
};
