<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tabular_preparation_revisions', function (Blueprint $table): void {
            $table->id();
            $table->string('country_code', 3)->index();
            $table->foreignId('warehouse_dataset_series_id')->constrained();
            $table->foreignId('reference_version_id')->constrained('warehouse_dataset_versions');
            $table->foreignId('created_by_user_id')->constrained('users');
            $table->string('name');
            $table->string('status')->index();
            $table->unsignedInteger('schema_version');
            $table->string('content_hash', 64);
            $table->json('configuration');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tabular_preparation_revisions');
    }
};
