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
        Schema::create('source_owners', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 3)->index();
            $table->foreignId('source_owner_type_id')->nullable()->constrained('source_owner_types')->restrictOnDelete();
            $table->string('name');
            $table->string('contact')->nullable();
            $table->string('provenance_uri', 2048)->nullable();
            $table->string('evidence_reference')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('source_owners');
    }
};
