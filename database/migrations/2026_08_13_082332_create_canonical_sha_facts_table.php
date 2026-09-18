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
            $table->string('fact_type', 20);
            $table->decimal('value', 24, 8);
            $table->string('unit', 100);
            $table->json('icha_dimensions');
            $table->json('icha_classification_versions');
            $table->string('expenditure_type', 20)->nullable();
            $table->decimal('split_ratio', 12, 8);
            $table->text('split_basis')->nullable();
            $table->json('lineage');
            $table->timestamps();

            $table->index(['country_code', 'period', 'geography']);
            $table->unique(['source_row_id', 'mapping_rule_id']);
        });

        $this->createImmutableTriggers();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->dropImmutableTriggers();
        Schema::dropIfExists('canonical_sha_facts');
    }

    /** @var array<int, string> */
    private const IMMUTABLE_TABLES = [
        'source_authorization_grant_events',
        'source_submissions',
        'staged_sources',
        'canonical_sha_facts',
    ];

    private function createImmutableTriggers(): void
    {
        match (DB::getDriverName()) {
            'pgsql' => $this->createPostgresTriggers(),
            'sqlite' => $this->createSqliteTriggers(),
            'mysql' => $this->createMysqlTriggers(),
            default => null,
        };
    }

    private function dropImmutableTriggers(): void
    {
        match (DB::getDriverName()) {
            'pgsql' => $this->dropPostgresTriggers(),
            'sqlite', 'mysql' => $this->dropSeparateTriggers(),
            default => null,
        };
    }

    private function createPostgresTriggers(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION reject_immutable_domain_record_change()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION '% records are immutable.', TG_TABLE_NAME;
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        foreach (self::IMMUTABLE_TABLES as $table) {
            DB::statement("CREATE TRIGGER {$table}_immutable BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION reject_immutable_domain_record_change()");
        }
    }

    private function createSqliteTriggers(): void
    {
        foreach (self::IMMUTABLE_TABLES as $table) {
            DB::statement("CREATE TRIGGER {$table}_immutable_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} records are immutable.'); END");
            DB::statement("CREATE TRIGGER {$table}_immutable_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} records are immutable.'); END");
        }
    }

    private function createMysqlTriggers(): void
    {
        foreach (self::IMMUTABLE_TABLES as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_immutable_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} records are immutable.'");
            DB::unprepared("CREATE TRIGGER {$table}_immutable_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} records are immutable.'");
        }
    }

    private function dropPostgresTriggers(): void
    {
        foreach (self::IMMUTABLE_TABLES as $table) {
            DB::statement("DROP TRIGGER IF EXISTS {$table}_immutable ON {$table}");
        }

        DB::statement('DROP FUNCTION IF EXISTS reject_immutable_domain_record_change()');
    }

    private function dropSeparateTriggers(): void
    {
        foreach (self::IMMUTABLE_TABLES as $table) {
            DB::statement("DROP TRIGGER IF EXISTS {$table}_immutable_update");
            DB::statement("DROP TRIGGER IF EXISTS {$table}_immutable_delete");
        }
    }
};
