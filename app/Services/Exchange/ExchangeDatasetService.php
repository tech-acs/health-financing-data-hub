<?php

namespace App\Services\Exchange;

use App\Models\ExchangeDataset;
use App\Models\ProcessingRun;
use App\Models\User;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ExchangeDatasetService
{
    public function __construct(private readonly WarehouseCollectionService $warehouse) {}

    public function admit(User $actor, ProcessingRun $run): void
    {
        abort_unless($run->status === 'RUNNING' && $run->country_code === $actor->country_code && $run->executed_by_user_id === $actor->id, 403);
        $contracts = $run->configuration['exchange'] ?? [];
        if ($contracts === []) {
            return;
        }
        $conditions = [];
        foreach ($run->inputs as $input) {
            $conditions[] = $this->warehouse->exchangeConditions($actor, $input['version_id']);
        }
        DB::transaction(function () use ($actor, $run, $contracts, $conditions): void {
            foreach ($contracts as $output => $contract) {
                $rows = $run->results[$output] ?? [];
                $this->validateRows($rows, $contract['fields']);
                if ($contract['requires_review']) {
                    $run->update(['findings' => [...$run->findings, 'admission' => ["{$output} requires separate review before Exchange admission."]]]);

                    continue;
                }
                ExchangeDataset::create([
                    'country_code' => $actor->country_code, 'processing_run_id' => $run->id,
                    'output_name' => $output, 'records' => $rows,
                    'metadata' => [
                        'name' => $contract['name'], 'coverage' => $contract['coverage'], 'fields' => $contract['fields'],
                        'quality' => ['status' => 'PASSED', 'findings' => []],
                        'provenance' => ['run_id' => $run->id, 'workflow' => $run->configuration['name'], 'workflow_version' => $run->configuration['version'], 'inputs' => $run->inputs, 'processor_versions' => $run->processor_versions,
                            'mappings' => array_values(array_map(fn (array $step): array => $step['mapping'], array_filter($run->configuration['steps'], fn (array $step): bool => $step['type'] === 'map')))],
                        'access_conditions' => $conditions, 'availability' => 'EXCHANGE_ONLY',
                    ],
                ]);
            }
        });
    }

    /** @return Collection<int, ExchangeDataset> */
    public function catalogue(User $actor): Collection
    {
        $this->authorizeCapability($actor, 'view:exchange-datasets');

        return ExchangeDataset::query()->where('country_code', $actor->country_code)->latest('id')->get()
            ->filter(fn (ExchangeDataset $dataset): bool => $this->canAccess($actor, $dataset))->values();
    }

    public function detail(User $actor, ExchangeDataset $dataset): ExchangeDataset
    {
        $this->authorizeCapability($actor, 'view:exchange-datasets');
        abort_unless($this->canAccess($actor, $dataset), 403);

        return $dataset;
    }

    public function canExport(User $actor, ExchangeDataset $dataset): bool
    {
        return $actor->country_code === config('health_financing.instance.country_code')
            && $actor->hasPermissionTo('view:exchange-datasets')
            && $actor->hasPermissionTo('export:exchange-datasets')
            && $this->canAccess($actor, $dataset, export: true);
    }

    /** @return array<int, array<string, mixed>> */
    public function preview(User $actor, ExchangeDataset $dataset): array
    {
        return array_slice($this->detail($actor, $dataset)->records, 0, 25);
    }

    public function export(User $actor, ExchangeDataset $dataset): StreamedResponse
    {
        abort_unless($this->canExport($actor, $dataset), 403);

        return response()->streamDownload(function () use ($dataset): void {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, array_column($dataset->metadata['fields'], 'name'));
            foreach ($dataset->records as $row) {
                fputcsv($stream, array_map(fn (array $field): string => (string) $row['data'][$field['name']], $dataset->metadata['fields']));
            }
            fclose($stream);
        }, 'exchange-dataset-'.$dataset->id.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @param array<int, array<string, mixed>> $rows @param array<int, array<string, mixed>> $fields */
    private function validateRows(array $rows, array $fields): void
    {
        if ($rows === []) {
            throw ValidationException::withMessages(['admission' => 'Selected output is empty; check the run inputs.']);
        }
        $names = array_column($fields, 'name');
        foreach ($rows as $index => $row) {
            if (! isset($row['data']) || ! is_array($row['data'])) {
                throw ValidationException::withMessages(['admission' => 'Output row '.($index + 1).' does not match the declared fields. Check the configured mapping and output.']);
            }
            $missing = array_diff($names, array_keys($row['data']));
            $unexpected = array_diff(array_keys($row['data']), $names);
            if ($missing !== [] || $unexpected !== []) {
                throw ValidationException::withMessages(['admission' => 'Output row '.($index + 1).' does not match the declared fields. Missing: '.(implode(', ', $missing) ?: 'none').'; unexpected: '.(implode(', ', $unexpected) ?: 'none').'. Update this output contract or its mapping.']);
            }
            foreach ($fields as $field) {
                $value = $row['data'][$field['name']];
                $valid = match ($field['type']) {
                    'string' => is_string($value),
                    'integer' => filter_var($value, FILTER_VALIDATE_INT) !== false,
                    'decimal' => is_scalar($value) && is_numeric($value),
                    'boolean' => is_bool($value),
                    default => false,
                };
                if (! $valid) {
                    throw ValidationException::withMessages(['admission' => 'Output row '.($index + 1).' has an invalid '.$field['name'].' (expected '.$field['type'].').']);
                }
            }
        }
    }

    private function authorizeCapability(User $actor, string $permission): void
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code') && $actor->hasPermissionTo($permission), 403);
    }

    private function canAccess(User $actor, ExchangeDataset $dataset, bool $export = false): bool
    {
        if ($dataset->country_code !== $actor->country_code) {
            return false;
        }
        foreach ($dataset->metadata['access_conditions'] as $condition) {
            try {
                $this->warehouse->authorizeExchangeAccess($actor, $condition, $export);
            } catch (AuthorizationException|HttpException|ValidationException) {
                return false;
            }
        }

        return true;
    }
}
