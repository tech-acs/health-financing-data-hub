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
        Schema::create('processing_mappings', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 3);
            $table->string('name');
            $table->unsignedInteger('version');
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->json('fields');
            $table->unique(['country_code', 'name', 'version']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('processing_mappings');
    }
};
