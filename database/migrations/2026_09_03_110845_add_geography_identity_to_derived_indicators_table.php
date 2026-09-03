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
        Schema::table('derived_indicators', function (Blueprint $table) {
            $table->foreignId('geography_id')->nullable()->after('geography')->constrained('geographies');
            $table->index(['geography_id', 'period']);
        });

        DB::table('derived_indicators')->whereNull('geography_id')->orderBy('id')->eachById(function (object $indicator): void {
            $geographyId = DB::table('geographies')->where('country_code', $indicator->country_code)->where('code', $indicator->geography)->value('id');
            if ($geographyId !== null) {
                DB::table('derived_indicators')->where('id', $indicator->id)->update(['geography_id' => $geographyId]);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('derived_indicators', function (Blueprint $table) {
            $table->dropConstrainedForeignId('geography_id');
        });
    }
};
