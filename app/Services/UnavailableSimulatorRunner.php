<?php

namespace App\Services;

use App\Contracts\SimulatorRunner;
use App\Exceptions\SimulatorIncompatibilityException;
use App\Models\SimulatorRun;

class UnavailableSimulatorRunner implements SimulatorRunner
{
    public function run(SimulatorRun $run): array
    {
        throw new SimulatorIncompatibilityException(
            'No simulator execution adapter is configured for this run.',
            ['code' => 'simulator_adapter_unavailable', 'model_version' => $run->model_version],
        );
    }
}
