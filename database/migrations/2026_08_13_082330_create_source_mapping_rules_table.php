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
        Schema::create('source_mapping_rules', function (Blueprint $table) {
            $table->id();
            $table->uuid('rule_id')->unique();
            $table->foreignId('data_source_id')->nullable()->constrained('data_sources')->nullOnDelete()->index();
            $table->string('country_code', 3)->index();
            $table->string('source_system', 255);
            $table->string('source_code', 255)->nullable();
            $table->string('source_label', 255);
            $table->string('source_classification', 100)->nullable();
            $table->string('source_classification_version', 100)->nullable();
            $table->json('icha_dimensions');
            $table->json('icha_classification_versions');
            $table->string('expenditure_type', 20)->nullable();
            $table->decimal('split_ratio', 12, 8)->default(1);
            $table->text('split_basis')->nullable();
            $table->string('status', 20)->index();
            $table->string('version', 50);
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_until')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();

            $table->index(['country_code', 'source_system', 'source_label']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('source_mapping_rules');
    }
};
