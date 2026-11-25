<?php

namespace App\Services\Processing;

use App\Models\BuiltInPipelineRun;
use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class BuiltInPipelineService
{
    private const EXECUTION_DEADLINE_MINUTES = 15;

    public function __construct(
        private readonly WarehouseCollectionService $lake,
        private readonly RawRecordReader $reader,
    ) {}

    /** @return Collection<int, WarehouseDatasetVersion> */
    public function inputs(User $actor): Collection
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code'), 403);

        return WarehouseDatasetVersion::query()->with('edition.series', 'grant')
            ->where('country_code', $actor->country_code)
            ->where('format', 'CSV')
            ->where(fn ($query) => $query
                ->where(fn ($own) => $own->whereNull('source_authorization_grant_id')->where('collected_by_user_id', $actor->id))
                ->orWhereHas('grant.authorizedUsers', fn ($users) => $users->whereKey($actor->id)))
            ->latest('id')->get()->filter(function (WarehouseDatasetVersion $version) use ($actor): bool {
                try {
                    $this->authorizeInput($actor, $version);

                    return true;
                } catch (AuthorizationException|HttpException|ValidationException) {
                    return false;
                }
            })->values();
    }

    public function canUseInput(User $actor, WarehouseDatasetVersion $version): bool
    {
        if ($actor->country_code !== config('health_financing.instance.country_code') || $version->country_code !== $actor->country_code || $version->format !== 'CSV') {
            return false;
        }

        try {
            $this->authorizeInput($actor, $version);

            return true;
        } catch (AuthorizationException|HttpException|ValidationException) {
            return false;
        }
    }

    /** @return Collection<int, BuiltInPipelineRun> */
    public function runs(User $actor): Collection
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code'), 403);
        $this->expireRuns($actor);

        return BuiltInPipelineRun::query()->where('pipeline', 'provider-register')->where('executed_by_user_id', $actor->id)->latest('id')->limit(50)->get();
    }

    /** @return Collection<int, BuiltInPipelineRun> */
    public function dependentRuns(User $actor, WarehouseDatasetVersion $version): Collection
    {
        $this->lake->view($actor, $version);

        return BuiltInPipelineRun::query()->where('pipeline', 'provider-register')->where('executed_by_user_id', $actor->id)
            ->where('warehouse_dataset_version_id', $version->id)->latest('id')->limit(50)->get()
            ->filter(function (BuiltInPipelineRun $run) use ($actor): bool {
                try {
                    $this->view($actor, $run);

                    return true;
                } catch (AuthorizationException|HttpException) {
                    return false;
                }
            })->values();
    }

    public function view(User $actor, BuiltInPipelineRun $run): BuiltInPipelineRun
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code') && $run->country_code === $actor->country_code && $run->executed_by_user_id === $actor->id, 403);
        if ($run->input->source_authorization_grant_id === null) {
            $this->lake->view($actor, $run->input);
        } else {
            $this->lake->authorizeResultDisclosure($actor, $run->input);
        }
        $this->expireRuns($actor);

        return $run->refresh();
    }

    /** @param array<string, mixed> $configuration */
    public function execute(User $actor, string $pipeline, int $versionId, array $configuration): BuiltInPipelineRun
    {
        $data = Validator::make(['pipeline' => $pipeline, 'configuration' => $configuration], [
            'pipeline' => ['required', Rule::in(['provider-register'])],
            'configuration.id_column' => ['required', 'string', 'max:255'],
            'configuration.name_column' => ['required', 'string', 'max:255', 'different:configuration.id_column'],
        ])->validate();
        $version = WarehouseDatasetVersion::findOrFail($versionId);
        $this->authorizeInput($actor, $version);
        $settings = $data['configuration'];
        $run = BuiltInPipelineRun::create([
            'country_code' => $actor->country_code, 'executed_by_user_id' => $actor->id,
            'warehouse_dataset_version_id' => $version->id, 'pipeline' => $pipeline,
            'pipeline_version' => '1.0.0', 'configuration_version' => hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR)),
            'input_checksum' => $version->checksum, 'configuration' => $settings,
            'status' => 'RUNNING', 'output' => [], 'findings' => [],
        ]);

        try {
            if ($version->format !== 'CSV') {
                throw ValidationException::withMessages(['input' => 'Provider register preparation requires a CSV input.']);
            }
            $this->authorizeInput($actor, $version);
            $disk = Storage::disk($version->storageDisk());
            if (! $disk->exists($version->file_path) || $disk->size($version->file_path) > 10 * 1024 * 1024) {
                throw ValidationException::withMessages(['input' => 'The original file is missing or exceeds the 10 MB processing limit.']);
            }
            $bytes = $disk->get($version->file_path);
            if (! hash_equals($version->checksum, hash('sha256', $bytes))) {
                throw ValidationException::withMessages(['input' => 'The original file checksum does not match the pinned version.']);
            }
            if (! mb_check_encoding($bytes, 'UTF-8')) {
                throw ValidationException::withMessages(['input' => 'The CSV must use UTF-8 encoding.']);
            }
            $records = $this->reader->csv($bytes);
            $header = $records->valid() ? $records->current()['values'] : false;
            if ($header === false || count(array_unique($header)) !== count($header)) {
                throw ValidationException::withMessages(['input' => 'The CSV needs a header with unique column names.']);
            }
            $idIndex = array_search($settings['id_column'], $header, true);
            $nameIndex = array_search($settings['name_column'], $header, true);
            if ($idIndex === false || $nameIndex === false) {
                throw ValidationException::withMessages(['mapping' => 'The configured columns must exist in the CSV header.']);
            }
            $rows = [];
            $records->next();
            while ($records->valid()) {
                $row = $records->current()['values'];
                $line = count($rows) + 1;
                if (count($row) !== count($header) || trim($row[$idIndex] ?? '') === '' || trim($row[$nameIndex] ?? '') === '') {
                    throw ValidationException::withMessages(['input' => "Record {$line} must have the expected columns and a provider ID and name."]);
                }
                $rows[] = ['data' => ['provider_id' => trim($row[$idIndex]), 'provider_name' => trim($row[$nameIndex])], 'lineage' => ['version_id' => $version->id, 'record' => $line]];
                if (count($rows) > 10000) {
                    throw ValidationException::withMessages(['input' => 'The CSV exceeds the 10,000 row processing limit.']);
                }
                $records->next();
            }
            if ($rows === []) {
                throw ValidationException::withMessages(['input' => 'The CSV contains no provider records.']);
            }
            $this->authorizeInput($actor, $version);
            $this->finish($run, 'SUCCEEDED', $rows, ['Prepared '.count($rows).' provider records.']);
        } catch (ValidationException $exception) {
            $this->finish($run, 'FAILED', [], collect($exception->errors())->flatten()->all());
        } catch (AuthorizationException|HttpException) {
            $this->finish($run, 'FAILED', [], ['Source authorization changed during processing. Request access before retrying.']);
        } catch (Throwable $exception) {
            report($exception);
            $this->finish($run, 'FAILED', [], ['Processing could not finish. Check the input and contact support with the run number.']);
        }

        $this->expireRuns($actor);

        return $run->refresh();
    }

    private function authorizeInput(User $actor, WarehouseDatasetVersion $version): void
    {
        if ($version->source_authorization_grant_id === null) {
            $this->lake->view($actor, $version);
        } else {
            $this->lake->authorizeProcessing($actor, $version);
            $this->lake->authorizeResultDisclosure($actor, $version);
        }
    }

    /** @param array<int, array<string, mixed>> $output @param list<string> $findings */
    private function finish(BuiltInPipelineRun $run, string $status, array $output, array $findings): void
    {
        BuiltInPipelineRun::query()->whereKey($run->id)->where('status', 'RUNNING')
            ->where('created_at', '>', now()->subMinutes(self::EXECUTION_DEADLINE_MINUTES))
            ->update(['status' => $status, 'output' => json_encode($output, JSON_THROW_ON_ERROR), 'findings' => json_encode($findings, JSON_THROW_ON_ERROR)]);
    }

    private function expireRuns(User $actor): void
    {
        BuiltInPipelineRun::query()->where('country_code', $actor->country_code)->where('executed_by_user_id', $actor->id)
            ->where('status', 'RUNNING')->where('created_at', '<=', now()->subMinutes(self::EXECUTION_DEADLINE_MINUTES))
            ->update(['status' => 'FAILED', 'output' => '[]', 'findings' => json_encode(['The run exceeded its execution deadline or was interrupted. Start a new run to retry.'], JSON_THROW_ON_ERROR)]);
    }
}
