<?php

namespace App\Jobs;

use App\Services\Processing\TabularPreparationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class PrepareTabularDataset implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 310;

    public bool $failOnTimeout = true;

    public function __construct(public int $runId)
    {
        $this->onConnection('tabular');
        $this->onQueue('tabular');
    }

    public function handle(TabularPreparationService $service): void
    {
        $service->process($this->runId);
    }

    public function failed(?Throwable $exception): void
    {
        app(TabularPreparationService::class)->interrupt($this->runId);
    }
}
