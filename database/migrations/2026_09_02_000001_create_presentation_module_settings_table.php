<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('presentation_module_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('country_code', 3)->index();
            $table->string('module', 60);
            $table->boolean('enabled')->default(true);
            $table->string('access_level', 30)->default('public');
            $table->string('view_permission', 100);
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['country_code', 'module']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('presentation_module_settings');
    }
};
