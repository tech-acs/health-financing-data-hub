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
        Schema::create('sha_account_quality_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sha_account_id')->constrained()->cascadeOnDelete();
            $table->string('code', 100);
            $table->string('severity', 20)->index();
            $table->text('message');
            $table->json('scope')->nullable();
            $table->json('details')->nullable();
            $table->boolean('resolved')->default(false);
            $table->timestamps();
            $table->index(['sha_account_id', 'resolved']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sha_account_quality_findings');
    }
};
