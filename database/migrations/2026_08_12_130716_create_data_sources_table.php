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
        Schema::create('data_sources', function (Blueprint $table) {
            $table->id();
            $table->uuid('data_source_id')->unique();
            $table->foreignId('source_owner_id')->constrained('source_owners');
            $table->string('country_code', 3)->index();
            $table->string('code', 100);
            $table->string('name');
            $table->string('type', 50);
            $table->text('description')->nullable();
            $table->string('status', 20)->default('ACTIVE')->index();
            $table->string('contact')->nullable();
            $table->string('provenance_uri', 2048)->nullable();
            $table->timestamps();
            $table->unique(['country_code', 'source_owner_id', 'code']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('data_sources');
    }
};
