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
        Schema::create('sdmx_mapping_profiles', function (Blueprint $table) {
            $table->id();
            $table->uuid('profile_id')->unique();
            $table->string('country_code', 3)->index();
            $table->string('name', 255);
            $table->string('version', 50);
            $table->json('mapping');
            $table->json('codelists')->nullable();
            $table->string('status', 20)->index();
            $table->foreignId('created_by_user_id')->constrained('users');
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();
            $table->unique(['country_code', 'name', 'version']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sdmx_mapping_profiles');
    }
};
