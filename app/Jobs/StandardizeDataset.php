<?php

namespace App\Jobs;

use App\Models\BuiltInPipelineRun;
use App\Services\Processing\StandardizationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class StandardizeDataset implements ShouldQueue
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

    public function handle(StandardizationService $service): void
    {
        $service->process($this->runId);
    }

    public function failed(?Throwable $exception): void
    {
        BuiltInPipelineRun::query()->whereKey($this->runId)->whereIn('status', ['QUEUED', 'RUNNING'])
            ->update(['status' => 'FAILED', 'completed_at' => now(), 'output' => '[]',
                'findings' => json_encode([['code' => 'interrupted', 'message' => 'The worker stopped. Start another run.']], JSON_THROW_ON_ERROR)]);
    }
}
