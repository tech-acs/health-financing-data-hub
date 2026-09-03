<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('national_report_lifecycle_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('national_report_artifact_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->string('country_code', 3);
            $table->string('from_status', 30);
            $table->string('to_status', 30);
            $table->text('reason')->nullable();
            $table->json('affected_scope');
            $table->foreignId('replacement_artifact_id')->nullable()->constrained('national_report_artifacts')->nullOnDelete();
            $table->timestamp('effective_at');
            $table->timestamps();
            $table->index(['country_code', 'effective_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('national_report_lifecycle_events');
    }
};
