<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var array<int, string> */
    private const TABLES = [
        'source_authorization_grant_events',
        'source_submissions',
        'staged_sources',
        'canonical_sha_facts',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        match (DB::getDriverName()) {
            'pgsql' => $this->createPostgresTriggers(),
            'sqlite' => $this->createSqliteTriggers(),
            'mysql' => $this->createMysqlTriggers(),
            default => null,
        };
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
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

        foreach (self::TABLES as $table) {
            DB::statement("CREATE TRIGGER {$table}_immutable BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION reject_immutable_domain_record_change()");
        }
    }

    private function createSqliteTriggers(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("CREATE TRIGGER {$table}_immutable_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} records are immutable.'); END");
            DB::statement("CREATE TRIGGER {$table}_immutable_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} records are immutable.'); END");
        }
    }

    private function createMysqlTriggers(): void
    {
        foreach (self::TABLES as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_immutable_update BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} records are immutable.'");
            DB::unprepared("CREATE TRIGGER {$table}_immutable_delete BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} records are immutable.'");
        }
    }

    private function dropPostgresTriggers(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("DROP TRIGGER IF EXISTS {$table}_immutable ON {$table}");
        }

        DB::statement('DROP FUNCTION IF EXISTS reject_immutable_domain_record_change()');
    }

    private function dropSeparateTriggers(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("DROP TRIGGER IF EXISTS {$table}_immutable_update");
            DB::statement("DROP TRIGGER IF EXISTS {$table}_immutable_delete");
        }
    }
};
