<?php

namespace Database\Factories;

use App\Models\SourceOwner;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SourceOwner>
 */
class SourceOwnerFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'country_code' => config('health_financing.instance.country_code'),
            'owner_type' => 'MoH',
            'name' => 'Ministry of Health',
            'contact' => 'health-financing@example.test',
            'provenance_uri' => 'https://example.test/source-owner',
            'evidence_reference' => 'OWNER-EVIDENCE-001',
        ];
    }
}
