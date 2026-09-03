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
        Schema::create('ghed_export_profiles', function (Blueprint $table) {
            $table->id();
            $table->uuid('profile_id')->unique();
            $table->string('country_code', 3)->index();
            $table->string('name');
            $table->string('version', 50);
            $table->string('source');
            $table->string('edition', 50);
            $table->date('effective_from');
            $table->date('effective_until');
            $table->foreignId('statistical_release_package_id')->constrained()->restrictOnDelete();
            $table->foreignId('sha_account_id')->constrained()->restrictOnDelete();
            $table->string('questionnaire_identity');
            $table->string('questionnaire_checksum', 64);
            $table->json('required_cells');
            $table->json('mappings');
            $table->string('status', 20)->index();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('supersedes_id')->nullable()->constrained('ghed_export_profiles')->nullOnDelete();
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
        Schema::dropIfExists('ghed_export_profiles');
    }
};
