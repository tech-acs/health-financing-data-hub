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
        Schema::create('national_report_artifacts', function (Blueprint $table) {
            $table->id();
            $table->uuid('report_id')->unique();
            $table->string('country_code', 3);
            $table->foreignId('statistical_release_package_id')->nullable()->constrained()->nullOnDelete();
            $table->json('release_manifest');
            $table->string('template_version', 50);
            $table->string('checksum', 64)->nullable();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 30);
            $table->string('storage_identity')->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();
            $table->index(['country_code', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('national_report_artifacts');
    }
};
