<?php

namespace App\Services\Processing;

use App\Enums\GeographyLevel;
use App\Models\ProcessingRun;
use App\Models\ProcessingWorkflow;
use App\Models\User;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\GeographyScopeResolver;
use App\Services\Warehouse\WarehouseCollectionService;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProcessingWorkflowService
{
    public function __construct(private readonly WarehouseCollectionService $warehouse, private readonly GeographyScopeResolver $geographies, private readonly ExchangeDatasetService $exchange, private readonly ProcessingMappingService $mappings) {}

    /** @param array<string, mixed> $definition */
    public function configure(User $actor, array $definition): ProcessingWorkflow
    {
        $this->authorizeManager($actor);
        $data = Validator::make($definition, [
            'name' => ['required', 'string', 'max:255'],
            'inputs' => ['required', 'array', 'min:1', 'max:5'],
            'inputs.*.name' => ['required', 'alpha_dash', 'max:50'],
            'inputs.*.default_version_id' => ['nullable', 'integer'],
            'steps' => ['required', 'array', 'min:1', 'max:10'],
            'steps.*.type' => ['required', Rule::in(['aggregate', 'union', 'map'])],
            'steps.*.input' => ['required', 'string'],
            'steps.*.output' => ['required', 'alpha_dash', 'max:50'],
            'steps.*.mapping_id' => ['required_if:steps.*.type,map', 'integer'],
            'steps.*.with' => ['required_if:steps.*.type,union', 'string'],
            'steps.*.group_by' => ['required_if:steps.*.type,aggregate', 'array', 'min:1', 'max:5'],
            'steps.*.group_by.*' => ['required', 'string', 'max:100'],
            'steps.*.value_field' => ['required_if:steps.*.type,aggregate', 'string', 'max:100'],
            'steps.*.target_level' => ['nullable', Rule::enum(GeographyLevel::class)],
            'outputs' => ['required', 'array', 'min:1'],
            'outputs.*' => ['required', 'string', 'distinct'],
            'exchange' => ['sometimes', 'array'],
            'exchange.*.dataset_key' => ['required', 'alpha_dash', 'max:100'],
            'exchange.*.name' => ['required', 'string', 'max:255'],
            'exchange.*.coverage' => ['required', 'string', 'max:100'],
            'exchange.*.requires_review' => ['required', 'boolean'],
            'exchange.*.fields' => ['required', 'array', 'min:1'],
            'exchange.*.fields.*.name' => ['required', 'string', 'max:100'],
            'exchange.*.fields.*.type' => ['required', Rule::in(['string', 'integer', 'decimal', 'boolean'])],
            'exchange.*.fields.*.meaning' => ['required', 'string', 'max:500'],
            'exchange.*.fields.*.unit' => ['nullable', 'string', 'max:100'],
        ])->validate();
        $available = [];
        foreach ($data['inputs'] as $input) {
            if (isset($available[$input['name']])) {
                throw ValidationException::withMessages(['inputs' => 'Input names must be unique.']);
            }
            $available[$input['name']] = true;
            if (isset($input['default_version_id'])) {
                $this->warehouse->processingVersion($actor, $input['default_version_id']);
            }
        }
        foreach ($data['steps'] as &$step) {
            if ($step['type'] === 'aggregate' && (count(array_unique($step['group_by'])) !== count($step['group_by']) || in_array($step['value_field'], $step['group_by'], true))) {
                throw ValidationException::withMessages(['steps' => 'Group fields must be distinct from the value field.']);
            }
            if (! isset($available[$step['input']]) || ($step['type'] === 'union' && ! isset($available[$step['with']])) || isset($available[$step['output']])) {
                throw ValidationException::withMessages(['steps' => 'Each step needs an available input and a new output name.']);
            }
            if ($step['type'] === 'map') {
                $mapping = $this->mappings->version($actor, $step['mapping_id']);
                $step['mapping'] = $mapping->only(['id', 'name', 'version', 'fields']);
                unset($step['mapping_id']);
            }
            $available[$step['output']] = true;
        }
        unset($step);
        foreach ($data['outputs'] as $output) {
            if (! in_array($output, array_column($data['steps'], 'output'), true)) {
                throw ValidationException::withMessages(['outputs' => 'Selected outputs must be produced by a step.']);
            }
        }
        foreach ($data['exchange'] ?? [] as $output => $contract) {
            $data['exchange'][$output]['dataset_key'] = mb_strtolower($contract['dataset_key']);
            if (! in_array($output, $data['outputs'], true) || count(array_unique(array_column($contract['fields'], 'name'))) !== count($contract['fields'])) {
                throw ValidationException::withMessages(['exchange' => 'Every Exchange contract must describe one selected output with distinct fields.']);
            }
        }

        return DB::transaction(function () use ($actor, $data): ProcessingWorkflow {
            $previous = ProcessingWorkflow::query()->where('name', $data['name'])->lockForUpdate()->max('version');

            return ProcessingWorkflow::create([...$data, 'version' => ($previous ?? 0) + 1,
                'country_code' => $actor->country_code, 'created_by_user_id' => $actor->id]);
        });
    }

    /** @param array<string, mixed> $bindings @param array<string, mixed> $parameters */
    public function execute(User $actor, ProcessingWorkflow $workflow, array $bindings, array $parameters = []): ProcessingRun
    {
        $this->authorizeUser($actor);
        abort_unless($workflow->country_code === $actor->country_code, 403);
        $bindingRules = [];
        foreach ($workflow->inputs as $input) {
            $bindingRules[$input['name']] = ['sometimes', 'integer'];
        }
        $bindings = Validator::make($bindings, $bindingRules)->validate();
        foreach ($parameters as $key => $value) {
            if (! is_string($key) || ! is_scalar($value) || mb_strlen($key) > 100) {
                throw ValidationException::withMessages(['parameters' => 'Parameters must be named scalar values.']);
            }
        }
        $pinned = [];
        $records = [];
        $versions = [];
        foreach ($workflow->inputs as $input) {
            $versionId = $bindings[$input['name']] ?? $input['default_version_id'] ?? null;
            if ($versionId === null) {
                throw ValidationException::withMessages(['inputs' => 'Bind a Warehouse version to '.$input['name'].' before execution.']);
            }
            $version = $this->warehouse->processingVersion($actor, $versionId);
            $this->warehouse->authorizeProcessing($actor, $version);
            $versions[$input['name']] = $version;
            $pinned[$input['name']] = ['version_id' => $version->id, 'checksum' => $version->checksum];
        }
        $run = ProcessingRun::create(['processing_workflow_id' => $workflow->id, 'executed_by_user_id' => $actor->id,
            'country_code' => $actor->country_code, 'status' => 'RUNNING', 'configuration' => $workflow->only(['name', 'version', 'inputs', 'steps', 'outputs', 'exchange']),
            'inputs' => $pinned, 'parameters' => $parameters, 'processor_versions' => ['aggregate' => '1.0.0', 'union' => '1.0.0', 'map' => '1.0.0'], 'results' => [], 'findings' => []]);
        try {
            foreach ($versions as $name => $version) {
                $sourceRows = $this->warehouse->processingRecords($actor, $version);
                $records[$name] = array_map(fn (array $source, int $index): array => ['data' => $source['record'],
                    'lineage' => [['version_id' => $version->id, 'row' => $index + 1, 'payload_locator' => $source['locator']]]], $sourceRows, array_keys($sourceRows));
            }
            $run->update(['results' => $records]);
            foreach ($workflow->steps as $step) {
                foreach ($versions as $version) {
                    $this->warehouse->authorizeProcessing($actor, $version);
                }
                $records[$step['output']] = match ($step['type']) {
                    'union' => $this->union($records[$step['input']], $records[$step['with']]),
                    'map' => $this->map($records[$step['input']], $step),
                    'aggregate' => $this->aggregate($records[$step['input']], $step),
                };
                $run->update(['results' => $records]);
            }
            $this->exchange->admit($actor, $run);
            $run->update(['status' => 'SUCCEEDED']);
        } catch (ValidationException $exception) {
            $run->update(['status' => 'FAILED', 'findings' => $exception->errors()]);
        } catch (AuthorizationException) {
            $run->update(['status' => 'FAILED', 'findings' => ['inputs' => ['Transformation authorization changed during execution. Request access before retrying.']]]);
        } catch (Throwable $exception) {
            $run->update(['status' => 'FAILED', 'findings' => ['processing' => ['Processing could not finish. Check the input file and configured fields; contact support with run #'.$run->id.' if the problem persists.']]]);
            report($exception);
        }

        return $run->refresh();
    }

    /** @return Collection<int, ProcessingWorkflow> */
    public function workflows(User $actor): Collection
    {
        $this->authorizeUser($actor);

        return ProcessingWorkflow::query()->latest('id')->get();
    }

    /** @return Collection<int, ProcessingRun> */
    public function runs(User $actor): Collection
    {
        $this->authorizeUser($actor);

        return ProcessingRun::query()->where('executed_by_user_id', $actor->id)->latest('id')->limit(50)->get();
    }

    public function viewRun(User $actor, ProcessingRun $run): ProcessingRun
    {
        $this->authorizeUser($actor);
        abort_unless($run->country_code === $actor->country_code && ($run->executed_by_user_id === $actor->id || $this->isManager($actor)), 403);
        foreach ($run->inputs as $input) {
            $this->warehouse->processingVersion($actor, $input['version_id']);
        }

        return $run;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array{group_by: array<int, string>, value_field: string, target_level?: string}  $step
     * @return array<int, array<string, mixed>>
     */
    private function aggregate(array $rows, array $step): array
    {
        $groups = [];
        foreach ($rows as $index => $row) {
            $data = $row['data'];
            foreach ([...$step['group_by'], $step['value_field']] as $field) {
                if (! array_key_exists($field, $data) || ! is_scalar($data[$field])) {
                    throw ValidationException::withMessages(['steps' => 'Row '.($index + 1).' is missing the configured field '.$field.'.']);
                }
            }
            if (isset($step['target_level'])) {
                if (! in_array('geography', $step['group_by'], true)) {
                    throw ValidationException::withMessages(['steps' => 'Geographic rollup requires geography among the group fields.']);
                }
                try {
                    $data['geography'] = $this->geographies->ancestorAtLevel((string) $data['geography'], GeographyLevel::from($step['target_level']))->code;
                } catch (ModelNotFoundException) {
                    throw ValidationException::withMessages(['steps' => 'Row '.($index + 1).' cannot reach the configured geography level. Check the active geography hierarchy.']);
                }
            }
            $key = json_encode(array_map(fn (string $field): mixed => $data[$field], $step['group_by']), JSON_THROW_ON_ERROR);
            if (! isset($groups[$key])) {
                $groups[$key] = ['value' => BigDecimal::zero(), 'fields' => array_intersect_key($data, array_flip($step['group_by'])), 'lineage' => []];
            }
            try {
                $groups[$key]['value'] = $groups[$key]['value']->plus(BigDecimal::of((string) $data[$step['value_field']]));
            } catch (Throwable) {
                throw ValidationException::withMessages(['steps' => 'Row '.($index + 1).' has a non-numeric '.$step['value_field'].'.']);
            }
            $groups[$key]['lineage'] = [...$groups[$key]['lineage'], ...$row['lineage']];
        }
        ksort($groups);

        return array_values(array_map(function (array $group) use ($step): array {
            $value = (string) $group['value'];

            return ['data' => [...$group['fields'], $step['value_field'] => str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value], 'lineage' => $group['lineage']];
        }, $groups));
    }

    /** @param array<int, array<string, mixed>> $first @param array<int, array<string, mixed>> $second @return array<int, array<string, mixed>> */
    private function union(array $first, array $second): array
    {
        $fields = null;
        foreach ([...$first, ...$second] as $index => $row) {
            $rowFields = array_keys($row['data']);
            sort($rowFields);
            $fields ??= $rowFields;
            if ($fields !== $rowFields) {
                throw ValidationException::withMessages(['steps' => 'Combined input row '.($index + 1).' has different fields. Configure compatible fields before combining datasets.']);
            }
        }

        return [...$first, ...$second];
    }

    /** @param array<int, array<string, mixed>> $rows @param array<string, mixed> $step @return array<int, array<string, mixed>> */
    private function map(array $rows, array $step): array
    {
        $mapped = [];
        foreach ($rows as $index => $row) {
            $data = [];
            foreach ($step['mapping']['fields'] as $field) {
                $source = $row['data'][$field['source']] ?? null;
                if ($source === null || $source === '') {
                    if ($field['required']) {
                        throw ValidationException::withMessages(['steps' => 'Row '.($index + 1).' is missing required mapping source '.$field['source'].' for '.$field['target'].'.']);
                    }
                    $source = '';
                }
                if (! is_scalar($source)) {
                    throw ValidationException::withMessages(['steps' => 'Row '.($index + 1).' has a non-scalar mapping source '.$field['source'].'.']);
                }
                $data[$field['target']] = $field['replacements'][(string) $source] ?? $source;
            }
            $mapped[] = ['data' => $data, 'lineage' => $row['lineage']];
        }

        return $mapped;
    }

    private function authorizeUser(User $actor): void
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code'), 403);
    }

    private function authorizeManager(User $actor): void
    {
        $this->authorizeUser($actor);
        Gate::forUser($actor)->authorize('manage:ingestion-pipelines');
    }

    private function isManager(User $actor): bool
    {
        return $actor->hasPermissionTo('manage:ingestion-pipelines');
    }
}
