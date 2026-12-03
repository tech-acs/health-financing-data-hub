<?php

namespace App\Services\Processing;

use App\Models\BuiltInPipelineRun;
use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class PassThroughService
{
    public function __construct(
        private readonly WarehouseCollectionService $lake,
        private readonly RawRecordReader $reader,
        private readonly ExchangeDatasetService $exchange,
    ) {}

    /** @return Collection<int, WarehouseDatasetVersion> */
    public function inputs(User $actor): Collection
    {
        return WarehouseDatasetVersion::query()->where('country_code', $actor->country_code)
            ->where('format', 'CSV')->whereIn('status', ['PRESERVED', 'READY'])
            ->whereNotNull('source_authorization_grant_id')->with('edition.series')
            ->latest('id')->limit(100)->get()->filter(function (WarehouseDatasetVersion $version) use ($actor): bool {
                try {
                    $this->authorizeInput($actor, $version);

                    return true;
                } catch (Throwable) {
                    return false;
                }
            })->values();
    }

    /** @return Collection<int, BuiltInPipelineRun> */
    public function runs(User $actor): Collection
    {
        return BuiltInPipelineRun::query()->where('country_code', $actor->country_code)
            ->where('pipeline', 'pass-through')->where('executed_by_user_id', $actor->id)
            ->latest('id')->limit(25)->get();
    }

    public function run(User $actor, int $inputId): BuiltInPipelineRun
    {
        Gate::forUser($actor)->authorize('execute:tabular-preparation');
        Gate::forUser($actor)->authorize('admit:tabular-datasets');
        $input = WarehouseDatasetVersion::query()->findOrFail($inputId);
        $this->authorizeInput($actor, $input);
        $run = BuiltInPipelineRun::create([
            'country_code' => $actor->country_code, 'executed_by_user_id' => $actor->id,
            'warehouse_dataset_version_id' => $input->id, 'pipeline' => 'pass-through',
            'pipeline_version' => '1.0.0', 'configuration_version' => hash('sha256', 'pass-through-v1'),
            'input_checksum' => $input->checksum, 'status' => 'RUNNING',
            'configuration' => ['transformation' => 'none', 'format' => 'CSV'],
            'output' => [], 'findings' => [], 'started_at' => now(), 'deadline_at' => now()->addSeconds(300),
        ]);
        try {
            [$headers, $output, $checksum] = $this->read($input);
            if (! hash_equals($run->input_checksum, $checksum)) {
                throw ValidationException::withMessages(['input' => 'The preserved original no longer matches its checksum.']);
            }
            $this->authorizeInput($actor->fresh(), $input->fresh());
            $run->update(['output' => $output, 'statistics' => ['scan_complete' => true, 'rows' => count($output), 'transformed_rows' => 0]]);
            $this->exchange->admitPassThrough($actor, $run, $headers);
            $run->update(['status' => 'SUCCEEDED', 'completed_at' => now()]);
        } catch (Throwable $exception) {
            $message = $exception instanceof ValidationException
                ? implode(' ', array_merge(...array_values($exception->errors())))
                : ($exception instanceof RawRecordException
                    ? "CSV record {$exception->location['record']}: {$exception->getMessage()}"
                    : 'The CSV could not be validated without changing it. Check the original and its source authorization.');
            if (! $exception instanceof ValidationException && ! $exception instanceof RawRecordException
                && ! $exception instanceof AuthorizationException && ! $exception instanceof HttpException) {
                report($exception);
            }
            $run->update(['status' => 'FAILED', 'findings' => [['message' => mb_substr($message, 0, 1000)]],
                'output' => [], 'completed_at' => now()]);
        }

        return $run->refresh();
    }

    public function view(User $actor, BuiltInPipelineRun $run): BuiltInPipelineRun
    {
        abort_unless($run->pipeline === 'pass-through' && $run->country_code === $actor->country_code
            && $run->executed_by_user_id === $actor->id, 403);
        $this->authorizeInput($actor, $run->input);

        return $run;
    }

    private function authorizeInput(User $actor, WarehouseDatasetVersion $input): void
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code')
            && $input->country_code === $actor->country_code && $input->format === 'CSV'
            && in_array($input->status, ['READY', 'PRESERVED'], true)
            && $input->source_authorization_grant_id !== null, 403);
        $this->lake->authorizeProcessing($actor, $input);
        $this->lake->authorizeResultDisclosure($actor, $input);
    }

    /** @return array{list<string>, list<array{data: array<string, string>, lineage: array<string, int>}>, string} */
    private function read(WarehouseDatasetVersion $input): array
    {
        $stream = Storage::disk($input->storageDisk())->readStream($input->file_path);
        if (! is_resource($stream)) {
            throw ValidationException::withMessages(['input' => 'The preserved CSV cannot be read.']);
        }
        try {
            $hash = hash_init('sha256');
            $bytes = 0;
            while (! feof($stream)) {
                $chunk = fread($stream, 8192);
                if ($chunk === false) {
                    throw ValidationException::withMessages(['input' => 'The preserved CSV cannot be read.']);
                }
                $bytes += strlen($chunk);
                if ($bytes > config('tabular.limits.bytes')) {
                    throw ValidationException::withMessages(['input' => 'The CSV exceeds the processing size limit.']);
                }
                hash_update($hash, $chunk);
            }
            rewind($stream);
            $headers = [];
            $output = [];
            foreach ($this->reader->strictCsv($stream, config('tabular.limits'), static function (): void {}) as $record) {
                $values = $record['values'];
                if ($headers === []) {
                    if (count($values) > config('tabular.limits.selected_columns')
                        || count($values) !== count(array_unique($values))
                        || collect($values)->contains(fn (string $value): bool => preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $value) !== 1)) {
                        throw ValidationException::withMessages(['input' => 'CSV headers must be unique, unchanged field names (letters, digits and underscores).']);
                    }
                    $headers = $values;

                    continue;
                }
                if (count($values) !== count($headers)) {
                    throw ValidationException::withMessages(['input' => "CSV row {$record['record']} has a different number of fields."]);
                }
                $output[] = ['data' => array_combine($headers, $values),
                    'lineage' => ['lake_version_id' => $input->id, 'record' => $record['record'], 'offset' => $record['offset']]];
            }
            if ($headers === [] || $output === []) {
                throw ValidationException::withMessages(['input' => 'The CSV needs a header and at least one data row.']);
            }

            return [$headers, $output, hash_final($hash)];
        } finally {
            fclose($stream);
        }
    }
}
