<?php

namespace App\Services\Processing;

use App\Models\BuiltInPipelineRun;
use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class BuiltInPipelineService
{
    public function __construct(private readonly WarehouseCollectionService $lake) {}

    /** @return Collection<int, WarehouseDatasetVersion> */
    public function inputs(User $actor): Collection
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code'), 403);

        return WarehouseDatasetVersion::query()->with('edition.series')
            ->where('country_code', $actor->country_code)
            ->where('collected_by_user_id', $actor->id)
            ->whereNull('source_authorization_grant_id')->where('format', 'CSV')
            ->latest('id')->get();
    }

    /** @return Collection<int, BuiltInPipelineRun> */
    public function runs(User $actor): Collection
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code'), 403);

        return BuiltInPipelineRun::query()->where('executed_by_user_id', $actor->id)->latest('id')->limit(50)->get();
    }

    public function view(User $actor, BuiltInPipelineRun $run): BuiltInPipelineRun
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code') && $run->country_code === $actor->country_code && $run->executed_by_user_id === $actor->id, 403);
        $this->lake->view($actor, $run->input);

        return $run;
    }

    /** @param array<string, mixed> $configuration */
    public function execute(User $actor, string $pipeline, int $versionId, array $configuration): BuiltInPipelineRun
    {
        $data = Validator::make(['pipeline' => $pipeline, 'configuration' => $configuration], [
            'pipeline' => ['required', Rule::in(['provider-register'])],
            'configuration.id_column' => ['required', 'string', 'max:255'],
            'configuration.name_column' => ['required', 'string', 'max:255', 'different:configuration.id_column'],
        ])->validate();
        $version = $this->lake->view($actor, WarehouseDatasetVersion::findOrFail($versionId));
        abort_unless($version->source_authorization_grant_id === null, 403);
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
            $disk = Storage::disk('local');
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
            $stream = fopen('php://temp', 'r+');
            fwrite($stream, $bytes);
            rewind($stream);
            $header = fgetcsv($stream, escape: '');
            if ($header === false || count(array_unique($header)) !== count($header)) {
                throw ValidationException::withMessages(['input' => 'The CSV needs a header with unique column names.']);
            }
            $idIndex = array_search($settings['id_column'], $header, true);
            $nameIndex = array_search($settings['name_column'], $header, true);
            if ($idIndex === false || $nameIndex === false) {
                throw ValidationException::withMessages(['mapping' => 'The configured columns must exist in the CSV header.']);
            }
            $rows = [];
            while (($row = fgetcsv($stream, escape: '')) !== false) {
                $line = count($rows) + 1;
                if (count($row) !== count($header) || trim($row[$idIndex] ?? '') === '' || trim($row[$nameIndex] ?? '') === '') {
                    throw ValidationException::withMessages(['input' => "Record {$line} must have the expected columns and a provider ID and name."]);
                }
                $rows[] = ['data' => ['provider_id' => trim($row[$idIndex]), 'provider_name' => trim($row[$nameIndex])], 'lineage' => ['version_id' => $version->id, 'record' => $line]];
                if (count($rows) > 10000) {
                    throw ValidationException::withMessages(['input' => 'The CSV exceeds the 10,000 row processing limit.']);
                }
            }
            fclose($stream);
            if ($rows === []) {
                throw ValidationException::withMessages(['input' => 'The CSV contains no provider records.']);
            }
            $run->update(['status' => 'SUCCEEDED', 'output' => $rows, 'findings' => ['Prepared '.count($rows).' provider records.']]);
        } catch (ValidationException $exception) {
            $run->update(['status' => 'FAILED', 'findings' => collect($exception->errors())->flatten()->all()]);
        } catch (Throwable $exception) {
            report($exception);
            $run->update(['status' => 'FAILED', 'findings' => ['Processing could not finish. Check the input and contact support with the run number.']]);
        }

        return $run->refresh();
    }
}
