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
        Schema::create('source_authorization_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('data_source_id')->nullable()->constrained('data_sources')->nullOnDelete()->index();
            $table->foreignId('source_owner_id')->constrained()->restrictOnDelete();
            $table->string('country_code', 3)->index();
            $table->string('source_name');
            $table->json('concepts');
            $table->json('periods');
            $table->json('geographies');
            $table->json('grains');
            $table->json('operations');
            $table->text('retention_terms');
            $table->text('reuse_terms');
            $table->text('publication_terms');
            $table->timestamp('effective_from');
            $table->timestamp('effective_until')->nullable();
            $table->string('status', 20)->index();
            $table->foreignId('superseded_by_id')->nullable()->constrained('source_authorization_grants')->nullOnDelete();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('revocation_reason')->nullable();
            $table->string('revocation_contact');
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('activated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approval_work_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('evidence_uri', 2048)->nullable();
            $table->string('evidence_reference')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('source_authorization_grants');
    }
};
