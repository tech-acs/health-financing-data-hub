<?php

namespace Database\Factories;

use App\Models\DiseaseClassification;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DiseaseClassification>
 */
class DiseaseClassificationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'dimension' => 'disease',
            'version' => 'SHA-DIS-2011',
            'title' => 'SHA disease classification',
            'source_name' => 'WHO, OECD and Eurostat',
            'source_uri' => 'https://www.who.int/publications/i/item/9789241564021',
            'source_published_year' => 2011,
            'verification_status' => 'VERIFIED',
            'verified_at' => now(),
            'notes' => null,
        ];
    }
}
