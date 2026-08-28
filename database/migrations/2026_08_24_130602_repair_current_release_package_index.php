<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS statistical_release_packages_one_current_per_period');
            DB::statement('CREATE UNIQUE INDEX statistical_release_packages_one_current_per_period ON statistical_release_packages (country_code, reference_period) WHERE is_current = 1');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS statistical_release_packages_one_current_per_period');
            DB::statement('CREATE UNIQUE INDEX statistical_release_packages_one_current_per_period ON statistical_release_packages (country_code, reference_period) WHERE is_current = true');
        }
    }
};
