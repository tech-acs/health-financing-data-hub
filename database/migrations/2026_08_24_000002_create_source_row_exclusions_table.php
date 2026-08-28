<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_row_exclusions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('source_row_id')->constrained()->restrictOnDelete();
            $table->string('country_code', 3)->index();
            $table->decimal('excluded_ratio', 12, 8);
            $table->string('reason_code', 100);
            $table->text('rationale');
            $table->string('evidence_reference', 2048)->nullable();
            $table->string('status', 20)->index();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approval_work_id')->nullable()->constrained('approval_works')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['source_row_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('source_row_exclusions');
    }
};
