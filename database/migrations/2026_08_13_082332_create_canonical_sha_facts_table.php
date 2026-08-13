<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('canonical_sha_facts', function (Blueprint $table) {
            $table->id();
            $table->uuid('fact_id')->unique();
            $table->foreignId('source_row_id')->constrained()->restrictOnDelete();
            $table->foreignId('staged_source_id')->constrained()->restrictOnDelete();
            $table->foreignId('mapping_rule_id')->constrained('source_mapping_rules')->restrictOnDelete();
            $table->string('country_code', 3)->index();
            $table->string('period', 50);
            $table->string('geography', 100);
            $table->string('grain', 100);
            $table->string('fact_type', 20);
            $table->decimal('value', 24, 8);
            $table->string('unit', 100);
            $table->json('icha_dimensions');
            $table->decimal('split_ratio', 12, 8);
            $table->text('split_basis')->nullable();
            $table->json('lineage');
            $table->timestamps();

            $table->index(['country_code', 'period', 'geography', 'grain']);
        });

        DB::statement("CREATE TRIGGER canonical_sha_facts_immutable_update BEFORE UPDATE ON canonical_sha_facts BEGIN SELECT RAISE(ABORT, 'Canonical SHA facts are immutable.'); END");
        DB::statement("CREATE TRIGGER canonical_sha_facts_immutable_delete BEFORE DELETE ON canonical_sha_facts BEGIN SELECT RAISE(ABORT, 'Canonical SHA facts are immutable.'); END");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS canonical_sha_facts_immutable_update');
        DB::statement('DROP TRIGGER IF EXISTS canonical_sha_facts_immutable_delete');
        Schema::dropIfExists('canonical_sha_facts');
    }
};
