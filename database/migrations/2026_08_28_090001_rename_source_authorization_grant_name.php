<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('source_authorization_grants', function (Blueprint $table): void {
            $table->renameColumn('source_name', 'name');
        });
    }

    public function down(): void
    {
        Schema::table('source_authorization_grants', function (Blueprint $table): void {
            $table->renameColumn('name', 'source_name');
        });
    }
};
