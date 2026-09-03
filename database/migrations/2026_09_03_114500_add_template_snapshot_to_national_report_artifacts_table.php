<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('national_report_artifacts', function (Blueprint $table): void {
            $table->foreignId('national_report_template_id')->nullable()->after('statistical_release_package_id')->constrained()->nullOnDelete();
            $table->json('template_snapshot')->nullable()->after('template_version');
        });
    }

    public function down(): void
    {
        Schema::table('national_report_artifacts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('national_report_template_id');
            $table->dropColumn('template_snapshot');
        });
    }
};
