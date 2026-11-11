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
        Schema::table('source_rows', function (Blueprint $table): void {
            $table->decimal('value', 24, 8)->nullable()->change();
        });
        Schema::table('derived_indicators', function (Blueprint $table): void {
            $table->decimal('value', 30, 12)->nullable()->change();
            $table->text('unrounded_value')->nullable()->change();
            $table->decimal('display_value', 24, 6)->nullable()->change();
        });
        Schema::table('sha_balancing_adjustments', function (Blueprint $table): void {
            $table->decimal('value', 24, 8)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['source_rows' => ['value'], 'derived_indicators' => ['value', 'unrounded_value', 'display_value'], 'sha_balancing_adjustments' => ['value']] as $table => $columns) {
            foreach ($columns as $column) {
                if (DB::table($table)->whereNull($column)->exists()) {
                    throw new RuntimeException('Cannot restore non-null material columns after retention disposal.');
                }
            }
        }
        Schema::table('source_rows', function (Blueprint $table): void {
            $table->decimal('value', 24, 8)->nullable(false)->change();
        });
        Schema::table('derived_indicators', function (Blueprint $table): void {
            $table->decimal('value', 30, 12)->nullable(false)->change();
            $table->text('unrounded_value')->nullable(false)->change();
            $table->decimal('display_value', 24, 6)->nullable(false)->change();
        });
        Schema::table('sha_balancing_adjustments', function (Blueprint $table): void {
            $table->decimal('value', 24, 8)->nullable(false)->change();
        });
    }
};
