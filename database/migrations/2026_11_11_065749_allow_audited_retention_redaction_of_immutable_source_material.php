<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<string, array<int, string>> */
    private const REDACTED_COLUMNS = [
        'source_submissions' => ['file_path', 'payload_content'],
        'staged_sources' => ['file_path', 'payload_content', 'payload_manifest'],
    ];

    public function up(): void
    {
        foreach (self::REDACTED_COLUMNS as $table => $redacted) {
            $this->replaceTrigger($table, $redacted, true);
        }
    }

    public function down(): void
    {
        foreach (self::REDACTED_COLUMNS as $table => $redacted) {
            $this->replaceTrigger($table, $redacted, false);
        }
    }

    /** @param array<int, string> $redacted */
    private function replaceTrigger(string $table, array $redacted, bool $allowRedaction): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'pgsql', 'mysql'], true)) {
            throw new RuntimeException('Retention redaction requires a supported immutable trigger implementation.');
        }
        $immutable = array_diff(Schema::getColumnListing($table), $redacted);
        $equal = array_map(fn (string $column): string => match ($driver) {
            'pgsql' => "NEW.\"{$column}\" IS NOT DISTINCT FROM OLD.\"{$column}\"",
            'mysql' => "NEW.`{$column}` <=> OLD.`{$column}`",
            default => "NEW.\"{$column}\" IS OLD.\"{$column}\"",
        }, $immutable);
        $allowed = implode(' AND ', [
            ...$equal,
            'NEW.file_path IS NULL', 'NEW.payload_content IS NULL',
            ...($table === 'staged_sources' ? [match ($driver) {
                'pgsql' => "NEW.payload_manifest::text = '[]'",
                'mysql' => 'JSON_LENGTH(NEW.payload_manifest) = 0',
                default => "NEW.payload_manifest = '[]'",
            }] : []),
            "EXISTS (SELECT 1 FROM source_authorization_withdrawals w WHERE w.source_authorization_grant_id = OLD.source_authorization_grant_id AND w.country_code = OLD.country_code AND w.retention_status IN ('PENDING_REVIEW', 'ISOLATION_REQUIRED'))",
        ]);

        if ($driver === 'pgsql') {
            DB::statement("DROP TRIGGER IF EXISTS {$table}_immutable ON {$table}");
            DB::unprepared("CREATE OR REPLACE FUNCTION {$table}_retention_guard() RETURNS trigger AS $$ BEGIN IF TG_OP = 'UPDATE' AND ".($allowRedaction ? "({$allowed})" : 'FALSE')." THEN RETURN NEW; END IF; RAISE EXCEPTION '{$table} records are immutable.'; END; $$ LANGUAGE plpgsql");
            DB::statement("CREATE TRIGGER {$table}_immutable BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION {$table}_retention_guard()");

            return;
        }

        DB::statement("DROP TRIGGER IF EXISTS {$table}_immutable_update");
        if ($driver === 'mysql') {
            DB::unprepared("CREATE TRIGGER {$table}_immutable_update BEFORE UPDATE ON {$table} FOR EACH ROW BEGIN IF NOT (".($allowRedaction ? $allowed : 'FALSE').") THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} records are immutable.'; END IF; END");

            return;
        }

        DB::statement("CREATE TRIGGER {$table}_immutable_update BEFORE UPDATE ON {$table} WHEN NOT (".($allowRedaction ? $allowed : '0').") BEGIN SELECT RAISE(ABORT, '{$table} records are immutable.'); END");
    }
};
