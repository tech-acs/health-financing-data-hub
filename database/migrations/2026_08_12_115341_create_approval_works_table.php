<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_works', function (Blueprint $table) {
            $table->id();
            $table->string('work_type', 50);
            $table->foreignId('owner_id')->constrained('users');
            $table->string('country_code', 3)->index();
            $table->string('release_context');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_works');
    }
};
