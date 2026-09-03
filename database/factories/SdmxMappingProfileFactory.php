<?php

namespace Database\Factories;

use App\Models\SdmxMappingProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SdmxMappingProfile>
 */
class SdmxMappingProfileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'profile_id' => (string) fake()->uuid(),
            'country_code' => config('health_financing.instance.country_code'),
            'name' => 'SDMX Mapping',
            'version' => 'sdmx-v1',
            'mapping' => ['dimensions' => ['REF_AREA' => 'geography', 'INDICATOR' => 'code', 'TIME_PERIOD' => 'period'], 'attributes' => ['UNIT_MEASURE' => 'unit', 'OBS_STATUS' => 'quality']],
            'codelists' => ['OBS_STATUS' => ['PASS', 'PARTIAL']],
            'status' => 'DRAFT',
            'created_by_user_id' => User::factory(),
            'activated_at' => null,
        ];
    }
}
