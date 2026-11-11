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
        Schema::create('source_authorization_withdrawals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_authorization_grant_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->string('country_code', 3);
            $table->string('concept');
            $table->string('period', 50);
            $table->string('geography', 100);
            $table->json('operations');
            $table->text('reason');
            $table->index(['country_code', 'source_authorization_grant_id']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('source_authorization_withdrawals');
    }
};
