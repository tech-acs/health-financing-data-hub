<?php

namespace App\Contracts;

use App\Models\SimulatorRun;

interface SimulatorRunner
{
    /**
     * @return array{payload: array<string, mixed>, result_version: string, lineage?: array<string, mixed>}
     */
    public function run(SimulatorRun $run): array;
}
