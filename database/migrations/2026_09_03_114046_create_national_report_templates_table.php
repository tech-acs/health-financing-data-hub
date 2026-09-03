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
        Schema::create('national_report_templates', function (Blueprint $table) {
            $table->id();
            $table->uuid('template_id')->unique();
            $table->string('country_code', 3)->index();
            $table->string('name');
            $table->string('version', 50);
            $table->json('chapters');
            $table->json('annex_configuration')->nullable();
            $table->string('status', 20)->index();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('supersedes_id')->nullable()->constrained('national_report_templates')->nullOnDelete();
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
        Schema::dropIfExists('national_report_templates');
    }
};
