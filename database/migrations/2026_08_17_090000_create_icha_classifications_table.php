<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('icha_classifications', function (Blueprint $table): void {
            $table->id();
            $table->string('dimension', 2);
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

        Schema::create('icha_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('icha_classification_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('title', 500);
            $table->unsignedTinyInteger('level');
            $table->string('parent_code', 30)->nullable();
            $table->boolean('is_selectable')->default(true);
            $table->string('source_reference', 255)->nullable();
            $table->timestamps();

            $table->unique(['icha_classification_id', 'code']);
            $table->unique(['id', 'icha_classification_id'], 'icha_code_classification_unique');
            $table->index(['icha_classification_id', 'parent_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('icha_codes');
        Schema::dropIfExists('icha_classifications');
    }
};
