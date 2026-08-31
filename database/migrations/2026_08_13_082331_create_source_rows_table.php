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
        Schema::create('source_rows', function (Blueprint $table) {
            $table->id();
            $table->uuid('source_row_id')->unique();
            $table->foreignId('staged_source_id')->constrained()->restrictOnDelete();
            $table->foreignId('mapping_rule_id')->nullable()->constrained('source_mapping_rules')->restrictOnDelete();
            $table->string('country_code', 3)->index();
            $table->string('concept', 255)->index();
            $table->string('source_code', 255)->nullable();
            $table->string('source_label', 255);
            $table->decimal('value', 24, 8);
            $table->string('unit', 100);
            $table->string('period', 50);
            $table->string('geography', 100);
            $table->string('status', 20)->index();
            $table->text('unmatched_reason')->nullable();
            $table->string('payload_locator', 255);
            $table->json('raw_payload')->nullable();
            $table->json('lineage')->nullable();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['staged_source_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('source_rows');
    }
};
