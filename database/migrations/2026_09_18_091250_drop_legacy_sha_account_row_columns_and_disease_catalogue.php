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
        Schema::table('sha_account_rows', function (Blueprint $table): void {
            $table->dropIndex(['disease_classification_version', 'disease_code']);
            $table->dropColumn(['hc', 'hp', 'hf', 'fs', 'disease_code', 'disease_classification_version']);
        });

        Schema::dropIfExists('disease_codes');
        Schema::dropIfExists('disease_classifications');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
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

        Schema::create('disease_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('disease_classification_id')->constrained()->cascadeOnDelete();
            $table->string('code', 50);
            $table->string('title', 500);
            $table->unsignedTinyInteger('level');
            $table->string('parent_code', 50)->nullable();
            $table->boolean('is_selectable')->default(true);
            $table->string('source_reference', 255)->nullable();
            $table->timestamps();
            $table->unique(['disease_classification_id', 'code']);
            $table->index(['disease_classification_id', 'parent_code']);
        });

        Schema::table('sha_account_rows', function (Blueprint $table): void {
            $table->string('hc', 255)->nullable()->after('sha_balancing_adjustment_id');
            $table->string('hp', 255)->nullable()->after('hc');
            $table->string('hf', 255)->nullable()->after('hp');
            $table->string('fs', 255)->nullable()->after('hf');
            $table->string('disease_code', 50)->nullable()->after('unit');
            $table->string('disease_classification_version', 50)->nullable()->after('disease_code');
            $table->index(['disease_classification_version', 'disease_code']);
        });
    }
};
