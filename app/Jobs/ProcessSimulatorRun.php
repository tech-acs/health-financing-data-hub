<?php

namespace App\Jobs;

use App\Contracts\SimulatorRunner;
use App\Enums\SimulatorRunStatus;
use App\Exceptions\SimulatorIncompatibilityException;
use App\Models\SimulatorResult;
use App\Models\SimulatorRun;
use App\Models\StatisticalReleasePackage;
use App\Services\ReleaseOutputService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ProcessSimulatorRun implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $runId) {}

    public function uniqueId(): string
    {
        return (string) $this->runId;
    }

    public function handle(SimulatorRunner $runner, ReleaseOutputService $outputs): void
    {
        $claimed = SimulatorRun::query()->whereKey($this->runId)->where('status', SimulatorRunStatus::Queued->value)->update([
            'status' => SimulatorRunStatus::Running,
            'started_at' => now(),
        ]);
        if ($claimed === 0) {
            return;
        }

        $run = SimulatorRun::query()->findOrFail($this->runId);

        try {
            $package = $run->getRelationValue('package');
            if (! $package instanceof StatisticalReleasePackage || ! $outputs->canPresent($package)) {
                throw new SimulatorIncompatibilityException('The baseline source authorization is no longer valid.', ['code' => 'baseline_authorization_withdrawn']);
            }
            $previous = SimulatorRun::query()->with('result')->where('bundle_fingerprint', $run->bundle_fingerprint)->where('status', SimulatorRunStatus::Succeeded->value)->whereKeyNot($run->id)->first();
            $previousResult = $previous?->result;
            $result = $previousResult === null ? $runner->run($run) : [
                'result_version' => $previousResult->getAttribute('result_version'),
                'payload' => $previousResult->getAttribute('payload'),
                'lineage' => ($previousResult->getAttribute('lineage') ?? []) + ['replayed_from_run_id' => $previous->run_id],
            ];
            DB::transaction(function () use ($run, $result, $outputs): void {
                $run = SimulatorRun::query()->lockForUpdate()->findOrFail($run->id);
                $package = $run->getRelationValue('package');
                if (! $package instanceof StatisticalReleasePackage || ! $outputs->canPresent($package)) {
                    throw new SimulatorIncompatibilityException('The baseline source authorization is no longer valid.', ['code' => 'baseline_authorization_withdrawn']);
                }
                if ($run->getRawOriginal('status') !== SimulatorRunStatus::Running->value) {
                    return;
                }
                SimulatorResult::create([
                    'result_id' => (string) Str::uuid(),
                    'simulator_run_id' => $run->id,
                    'country_code' => $run->country_code,
                    'result_version' => $result['result_version'],
                    'data_type' => 'MODELED',
                    'value_type' => 'PROJECTED',
                    'payload' => $result['payload'],
                    'lineage' => ($result['lineage'] ?? []) + [
                        'bundle_fingerprint' => $run->bundle_fingerprint,
                        'baseline_package_id' => $run->baseline_package_id,
                        'baseline_version' => $run->baseline_version,
                    ],
                ]);
                $run->update(['status' => SimulatorRunStatus::Succeeded, 'completed_at' => now()]);
            });
        } catch (SimulatorIncompatibilityException $exception) {
            SimulatorRun::query()->whereKey($run->id)->where('status', SimulatorRunStatus::Running->value)->update([
                'status' => SimulatorRunStatus::Failed,
                'failure_code' => $exception->details['code'] ?? 'incompatible_bundle',
                'failure_reason' => $exception->getMessage(),
                'failure_details' => $exception->details,
                'completed_at' => now(),
            ]);
        } catch (Throwable $exception) {
            Log::error('Simulator runner failed.', ['run_id' => $run->run_id, 'exception' => $exception]);
            SimulatorRun::query()->whereKey($run->id)->where('status', SimulatorRunStatus::Running->value)->update([
                'status' => SimulatorRunStatus::Failed,
                'failure_code' => 'runner_failed',
                'failure_reason' => 'The simulator runner failed. See the application logs for more information.',
                'completed_at' => now(),
            ]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Simulator run job failed.', ['run_id' => $this->runId, 'exception' => $exception]);
        SimulatorRun::query()->whereKey($this->runId)->whereIn('status', [SimulatorRunStatus::Queued->value, SimulatorRunStatus::Running->value])->update([
            'status' => SimulatorRunStatus::Failed,
            'failure_code' => 'job_failed',
            'failure_reason' => 'The simulator job failed. See the run details or application logs for more information.',
            'completed_at' => now(),
        ]);
    }
}
