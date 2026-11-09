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
        Schema::create('exchange_dataset_relationships', function (Blueprint $table) {
            $table->id();
            $table->string('country_code', 3)->index();
            $table->foreignId('left_dataset_id')->constrained('exchange_datasets');
            $table->string('left_field');
            $table->foreignId('right_dataset_id')->constrained('exchange_datasets')->index();
            $table->string('right_field');
            $table->text('description');
            $table->foreignId('created_by_user_id')->constrained('users');
            $table->timestamps();
            $table->unique(['left_dataset_id', 'left_field', 'right_dataset_id', 'right_field'], 'exchange_relationship_pair_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('exchange_dataset_relationships');
    }
};
