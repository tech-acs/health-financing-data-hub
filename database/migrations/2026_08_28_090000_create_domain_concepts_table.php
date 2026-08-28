<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domain_concepts', function (Blueprint $table): void {
            $table->id();
            $table->string('country_code', 3);
            $table->string('domain');
            $table->string('code');
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['country_code', 'code']);
            $table->index(['country_code', 'domain']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domain_concepts');
    }
};
