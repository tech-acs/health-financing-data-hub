<?php

namespace Database\Factories;

use App\Enums\SimulatorRunStatus;
use App\Models\SimulatorRun;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SimulatorRun>
 */
class SimulatorRunFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'run_id' => (string) Str::uuid(),
            'country_code' => config('health_financing.instance.country_code'),
            'statistical_release_package_id' => StatisticalReleasePackage::factory(),
            'baseline_package_id' => (string) Str::uuid(),
            'baseline_version' => 'release-v1',
            'baseline_manifest' => ['package_version' => 'release-v1'],
            'selected_cells' => [['code' => 'CHE_TOTAL', 'unit' => 'ETB']],
            'external_inputs' => [['key' => 'gdp', 'version' => 'reference-v1']],
            'parameters' => ['scenario' => 'baseline', 'unit' => 'ETB'],
            'model_version' => 'model-v1',
            'calibration_version' => 'calibration-v1',
            'horizon' => '2025-2030',
            'contract_version' => 'simulator-contract-v1',
            'environment' => 'testing',
            'bundle_fingerprint' => hash('sha256', 'simulator-run'),
            'status' => SimulatorRunStatus::Queued,
            'submitted_by_user_id' => User::factory(),
        ];
    }

    public function status(SimulatorRunStatus $status): static
    {
        return $this->state(['status' => $status]);
    }
}
