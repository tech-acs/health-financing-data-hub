<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('source_mapping_rules', 'expenditure_type')) {
            Schema::table('source_mapping_rules', function (Blueprint $table): void {
                $table->string('expenditure_type', 20)->nullable()->after('icha_dimensions');
            });
        }

        if (! Schema::hasColumn('canonical_sha_facts', 'expenditure_type')) {
            Schema::table('canonical_sha_facts', function (Blueprint $table): void {
                $table->string('expenditure_type', 20)->nullable()->after('icha_dimensions');
            });
        }

        DB::table('source_mapping_rules')->get()->each(function (object $rule): void {
            $dimensions = json_decode((string) $rule->icha_dimensions, true);
            $type = is_array($dimensions) ? ($dimensions['expenditure_type'] ?? null) : null;

            DB::table('source_mapping_rules')->where('id', $rule->id)->update(['expenditure_type' => $type]);
        });

    }

    public function down(): void
    {
        Schema::table('canonical_sha_facts', function (Blueprint $table): void {
            $table->dropColumn('expenditure_type');
        });

        Schema::table('source_mapping_rules', function (Blueprint $table): void {
            $table->dropColumn('expenditure_type');
        });
    }
};
