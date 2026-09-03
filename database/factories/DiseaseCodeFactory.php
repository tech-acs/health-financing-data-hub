<?php

namespace Database\Factories;

use App\Models\DiseaseClassification;
use App\Models\DiseaseCode;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DiseaseCode>
 */
class DiseaseCodeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'disease_classification_id' => DiseaseClassification::factory(),
            'code' => 'DIS.'.$this->faker->unique()->numberBetween(1, 999),
            'title' => 'Infectious and parasitic diseases',
            'level' => 1,
            'parent_code' => null,
            'is_selectable' => true,
            'source_reference' => 'SHA DIS 2011',
        ];
    }
}
