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
        Schema::create('disclosure_clearances', function (Blueprint $table) {
            $table->id();
            $table->uuid('clearance_id')->unique();
            $table->string('country_code', 3)->index();
            $table->string('artifact_type', 50);
            $table->unsignedBigInteger('artifact_id');
            $table->string('output_type', 50);
            $table->unsignedBigInteger('output_id');
            $table->foreignId('statistical_release_package_id')->nullable()->constrained();
            $table->string('audience', 50);
            $table->json('assessment');
            $table->json('source_terms')->nullable();
            $table->string('decision', 30)->index();
            $table->json('transformation')->nullable();
            $table->json('limitations')->nullable();
            $table->foreignId('reviewer_user_id')->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('re_review_at')->nullable();
            $table->json('manifest_linkage');
            $table->index(['output_type', 'output_id', 'audience']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('disclosure_clearances');
    }
};
