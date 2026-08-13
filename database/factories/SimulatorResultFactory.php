<?php

namespace Database\Factories;

use App\Models\SimulatorResult;
use App\Models\SimulatorRun;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SimulatorResult>
 */
class SimulatorResultFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'result_id' => (string) Str::uuid(),
            'simulator_run_id' => SimulatorRun::factory(),
            'country_code' => config('health_financing.instance.country_code'),
            'result_version' => 'result-v1',
            'data_type' => 'MODELED',
            'value_type' => 'PROJECTED',
            'payload' => ['cells' => [['code' => 'CHE_TOTAL', 'value' => 100]]],
            'lineage' => ['contract_version' => 'simulator-contract-v1'],
        ];
    }
}
