<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('geographies', 'description')) {
            Schema::table('geographies', function (Blueprint $table): void {
                $table->dropColumn('description');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('geographies', 'description')) {
            Schema::table('geographies', function (Blueprint $table): void {
                $table->text('description')->nullable();
            });
        }
    }
};
