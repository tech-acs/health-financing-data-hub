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
        Schema::create('ghed_submission_packages', function (Blueprint $table): void {
            $table->id();
            $table->uuid('package_id')->unique();
            $table->string('country_code', 3)->index();
            $table->foreignId('statistical_release_package_id')->constrained()->restrictOnDelete();
            $table->foreignId('ghed_export_profile_id')->constrained()->restrictOnDelete();
            $table->string('release_version', 50);
            $table->string('profile_version', 50);
            $table->json('release_manifest');
            $table->json('profile_snapshot');
            $table->json('mapping_report');
            $table->string('checksum', 64)->nullable();
            $table->string('storage_identity')->nullable();
            $table->string('status', 20)->index();
            $table->text('failure_reason')->nullable();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ghed_submission_packages');
    }
};
