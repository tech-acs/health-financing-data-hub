<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('geography_imports', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 3);
            $table->foreignId('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('storage_disk');
            $table->string('file_path');
            $table->string('original_filename');
            $table->json('column_mapping');
            $table->string('status')->default('queued');
            $table->unsignedInteger('rows_processed')->default(0);
            $table->unsignedInteger('rows_imported')->default(0);
            $table->unsignedInteger('rows_rejected')->default(0);
            $table->unsignedInteger('geographies_inserted')->default(0);
            $table->unsignedInteger('geographies_updated')->default(0);
            $table->unsignedInteger('geographies_unchanged')->default(0);
            $table->json('row_errors')->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['country_code', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('geography_imports');
    }
};
