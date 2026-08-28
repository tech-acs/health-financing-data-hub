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
        Schema::create('application_instances', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('singleton_key')->default(1)->unique();
            $table->string('instance_id', 64)->unique();
            $table->char('country_code', 3)->unique();
            $table->string('instance_name')->nullable();
            $table->string('default_locale', 16)->default('en');
            $table->string('timezone', 64)->default('UTC');
            $table->char('currency_code', 3)->nullable();
            $table->unsignedTinyInteger('fiscal_year_start_month')->nullable();
            $table->timestamp('installed_at');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('application_instances');
    }
};
