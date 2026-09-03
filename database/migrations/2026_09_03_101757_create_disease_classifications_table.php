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
        Schema::create('disease_classifications', function (Blueprint $table): void {
            $table->id();
            $table->string('dimension', 30)->default('disease');
            $table->string('version', 50);
            $table->string('title', 255);
            $table->string('source_name', 255);
            $table->string('source_uri', 2048);
            $table->unsignedSmallInteger('source_published_year');
            $table->string('verification_status', 30);
            $table->timestamp('verified_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['dimension', 'version']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('disease_classifications');
    }
};
