<?php

namespace App\Services\Processing;

use App\Enums\GeographyLevel;
use App\Models\ProcessingRun;
use App\Models\ProcessingWorkflow;
use App\Models\User;
use App\Models\WarehouseDatasetVersion;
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
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class ProcessingWorkflowService
{
    public function __construct(private readonly WarehouseCollectionService $warehouse, private readonly GeographyScopeResolver $geographies, private readonly ExchangeDatasetService $exchange, private readonly ProcessingMappingService $mappings, private readonly DatasetDependencyService $dependencies, private readonly ProcessingFieldSemantics $fieldSemantics) {}

    /** @param array<string, mixed> $definition */
    public function configure(User $actor, array $definition): ProcessingWorkflow
    {
        $this->authorizeManager($actor);
        $data = Validator::make($definition, [
            'name' => ['required', 'string', 'max:255'],
            'inputs' => ['required', 'array', 'min:1', 'max:5'],
            'inputs.*.name' => ['required', 'alpha_dash', 'max:50'],
            'inputs.*.default_version_id' => ['nullable', 'integer'],
            'inputs.*.source' => ['sometimes', Rule::in(['warehouse', 'exchange'])],
            'inputs.*.required_fields' => ['sometimes', 'array'],
            'inputs.*.required_fields.*.name' => ['required', 'string', 'max:100'],
            'inputs.*.required_fields.*.type' => ['required', Rule::in(['string', 'integer', 'decimal', 'boolean'])],
            'inputs.*.required_fields.*.meaning' => ['sometimes', 'string', 'max:500'],
            'inputs.*.required_fields.*.unit' => ['nullable', 'string', 'max:100'],
            'inputs.*.required_fields.*.currency' => ['nullable', 'string', 'max:20'],
            'steps' => ['required', 'array', 'min:1', 'max:10'],
            'steps.*.type' => ['required', Rule::in(['aggregate', 'union', 'map', 'join'])],
            'steps.*.input' => ['required', 'string'],
            'steps.*.output' => ['required', 'alpha_dash', 'max:50'],
            'steps.*.mapping_id' => ['required_if:steps.*.type,map', 'integer'],
            'steps.*.with' => ['nullable', 'string'],
            'steps.*.left_field' => ['required_if:steps.*.type,join', 'string', 'max:100'],
            'steps.*.right_field' => ['required_if:steps.*.type,join', 'string', 'max:100'],
            'steps.*.key_meaning' => ['required_if:steps.*.type,join', 'string', 'max:500'],
            'steps.*.select' => ['required_if:steps.*.type,join', 'array', 'min:1'],
            'steps.*.select.*.field' => ['required', 'string', 'max:100'],
            'steps.*.select.*.as' => ['required', 'string', 'max:100'],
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
            'exchange.*.fields.*.currency' => ['nullable', 'string', 'max:20'],
        ])->validate();
        $available = [];
        foreach ($data['inputs'] as $input) {
            if (isset($available[$input['name']])) {
                throw ValidationException::withMessages(['inputs' => 'Input names must be unique.']);
            }
            $available[$input['name']] = true;
            if (isset($input['default_version_id'])) {
                if (($input['source'] ?? 'warehouse') === 'exchange') {
                    $this->exchange->processingInput($actor, $input['default_version_id']);
                } else {
                    $this->warehouse->processingVersion($actor, $input['default_version_id']);
                }
            }
            if (count(array_unique(array_column($input['required_fields'] ?? [], 'name'))) !== count($input['required_fields'] ?? [])) {
                throw ValidationException::withMessages(['inputs' => 'Required field names must be distinct.']);
            }
        }
        foreach ($data['steps'] as &$step) {
            if (in_array($step['type'], ['union', 'join'], true) && blank($step['with'] ?? null)) {
                throw ValidationException::withMessages(['steps' => 'Union and join steps require a named second input.']);
            }
            if ($step['type'] === 'aggregate' && (count(array_unique($step['group_by'])) !== count($step['group_by']) || in_array($step['value_field'], $step['group_by'], true))) {
                throw ValidationException::withMessages(['steps' => 'Group fields must be distinct from the value field.']);
            }
            if (! isset($available[$step['input']]) || (in_array($step['type'], ['union', 'join'], true) && ! isset($available[$step['with']])) || isset($available[$step['output']])) {
                throw ValidationException::withMessages(['steps' => 'Each step needs an available input and a new output name.']);
            }
            if ($step['type'] === 'join' && (count(array_unique(array_column($step['select'], 'as'))) !== count($step['select']) || in_array($step['left_field'], array_column($step['select'], 'as'), true))) {
                throw ValidationException::withMessages(['steps' => 'Joined field names must be distinct and cannot replace the join key.']);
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
        $resolved = $this->resolveInputs($actor, $workflow, $bindings);
        foreach ($resolved as $name => $input) {
            if ($input['status'] !== 'available') {
                if ($input['status'] === 'restricted') {
                    throw new AuthorizationException($name.': Input access is restricted.');
                }
                throw ValidationException::withMessages(['inputs' => $name.': '.$input['message']]);
            }
        }
        foreach ($parameters as $key => $value) {
            if (! is_string($key) || ! is_scalar($value) || mb_strlen($key) > 100) {
                throw ValidationException::withMessages(['parameters' => 'Parameters must be named scalar values.']);
            }
        }
        $pinned = [];
        $records = [];
        foreach ($resolved as $name => $input) {
            $source = $input['source'];
            $versionId = $input['version_id'];
            if ($source === 'warehouse') {
                $version = $this->warehouse->processingVersion($actor, $versionId);
                $this->warehouse->authorizeProcessing($actor, $version);
                $pinned[$name] = ['source' => $source, 'version_id' => $versionId, 'checksum' => $version->checksum];
            } else {
                $dataset = $this->exchange->processingInput($actor, $versionId);
                $pinned[$name] = ['source' => $source, 'version_id' => $versionId, 'checksum' => $input['checksum']];
            }
        }
        $run = ProcessingRun::create(['processing_workflow_id' => $workflow->id, 'executed_by_user_id' => $actor->id,
            'country_code' => $actor->country_code, 'status' => 'RUNNING', 'configuration' => $workflow->only(['name', 'version', 'inputs', 'steps', 'outputs', 'exchange']),
            'inputs' => $pinned, 'parameters' => $parameters, 'processor_versions' => ['aggregate' => '1.0.0', 'union' => '1.0.0', 'map' => '1.0.0', 'join' => '1.0.0'], 'results' => [], 'findings' => []]);
        foreach ($pinned as $input) {
            $this->dependencies->record($run->country_code, $input['source'], $input['version_id'], 'processing_run', $run->id);
        }
        try {
            $fieldsByNode = [];
            foreach ($pinned as $name => $input) {
                if ($input['source'] === 'warehouse') {
                    $version = $this->warehouse->processingVersion($actor, $input['version_id']);
                    $sourceRows = $this->warehouse->processingRecords($actor, $version);
                    $records[$name] = array_map(fn (array $source, int $index): array => ['data' => $source['record'],
                        'lineage' => [['version_id' => $version->id, 'row' => $index + 1, 'payload_locator' => $source['locator']]]], $sourceRows, array_keys($sourceRows));
                    $manifest = $version->getAttribute('pipeline_manifest');
                    $fieldsByNode[$name] = is_array($manifest) ? ($manifest['field_descriptions'] ?? []) : [];
                } else {
                    $records[$name] = $this->exchange->processingRecords($actor, $input['version_id'], $input['checksum']);
                    $fieldsByNode[$name] = $this->exchange->processingInput($actor, $input['version_id'])->metadata['fields'] ?? [];
                }
                $this->validateInputFields($records[$name], collect($workflow->inputs)->firstWhere('name', $name)['required_fields'] ?? [], $name);
            }
            $run->update(['results' => $records]);
            foreach ($workflow->steps as $step) {
                foreach ($pinned as $input) {
                    if ($input['source'] === 'warehouse') {
                        $this->warehouse->authorizeProcessing($actor, $this->warehouse->processingVersion($actor, $input['version_id']));
                    } else {
                        $this->exchange->processingInput($actor, $input['version_id']);
                    }
                }
                $fieldsByNode[$step['output']] = $this->fieldSemantics->advance($fieldsByNode, $step);
                $records[$step['output']] = match ($step['type']) {
                    'union' => $this->union($records[$step['input']], $records[$step['with']]),
                    'map' => $this->map($records[$step['input']], $step),
                    'aggregate' => $this->aggregate($records[$step['input']], $step),
                    'join' => $this->join($records[$step['input']], $records[$step['with']], $step),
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

        return ProcessingRun::query()->select(['id', 'processing_workflow_id', 'executed_by_user_id', 'country_code', 'status', 'created_at'])
            ->where('executed_by_user_id', $actor->id)->latest('id')->limit(50)->get();
    }

    /** @return Collection<int, ProcessingRun> */
    public function dependentRuns(User $actor, WarehouseDatasetVersion $version): Collection
    {
        $this->warehouse->view($actor, $version);
        $ids = collect($this->dependencies->dependents($version->country_code, 'warehouse', $version->id, 500))
            ->filter(fn (array $node): bool => $node['kind'] === 'processing_run')->pluck('id');

        return ProcessingRun::query()->select(['id', 'country_code', 'executed_by_user_id', 'inputs', 'status', 'created_at'])
            ->where('country_code', $actor->country_code)->whereIn('id', $ids)->latest('id')->limit(200)->get()
            ->filter(function (ProcessingRun $run) use ($actor): bool {
                if ($run->executed_by_user_id !== $actor->id && ! $this->isManager($actor)) {
                    return false;
                }

                return $this->viewRun($actor, $run)->getAttribute('audit_redacted') === false;
            })->take(50)->values();
    }

    public function viewRun(User $actor, ProcessingRun $run): ProcessingRun
    {
        $this->authorizeUser($actor);
        abort_unless($run->country_code === $actor->country_code && ($run->executed_by_user_id === $actor->id || $this->isManager($actor)), 403);
        $redacted = false;
        foreach ($run->inputs as $input) {
            try {
                if (($input['source'] ?? 'warehouse') === 'exchange') {
                    $this->exchange->inspectProcessingInput($actor, $input['version_id']);
                } else {
                    $this->warehouse->authorizeResultDisclosure($actor, $this->warehouse->processingVersion($actor, $input['version_id']));
                }
            } catch (AuthorizationException|HttpException $exception) {
                $redacted = true;
            }
        }
        if ($redacted) {
            $run->setAttribute('results', []);
        }
        $run->setAttribute('audit_redacted', $redacted);

        return $run;
    }

    /** @param array<string, mixed> $bindings @return array<string, array<string, mixed>> */
    public function resolveInputs(User $actor, ProcessingWorkflow $workflow, array $bindings = []): array
    {
        $this->authorizeUser($actor);
        abort_unless($workflow->country_code === $actor->country_code, 403);
        $rules = [];
        foreach ($workflow->inputs as $input) {
            $rules[$input['name']] = ['sometimes', 'integer'];
        }
        if (array_diff(array_keys($bindings), array_keys($rules)) !== []) {
            throw ValidationException::withMessages(['bindings' => 'Unknown input binding.']);
        }
        $bindings = Validator::make(array_filter($bindings, fn ($id) => $id !== '' && $id !== null), $rules)->validate();
        $resolved = [];
        foreach ($workflow->inputs as $input) {
            $name = $input['name'];
            $source = $input['source'] ?? 'warehouse';
            $id = $bindings[$name] ?? $input['default_version_id'] ?? null;
            $entry = ['source' => $source, 'version_id' => $id, 'status' => 'missing', 'message' => 'Bind a '.$source.' version before execution.'];
            if ($id !== null) {
                try {
                    if ($source === 'warehouse') {
                        $version = $this->warehouse->processingVersion($actor, $id);
                        $this->warehouse->authorizeProcessing($actor, $version);
                        $sourceRows = $this->warehouse->processingRecords($actor, $version);
                        $this->validateInputFields(array_map(fn (array $row): array => ['data' => $row['record']], $sourceRows), $input['required_fields'] ?? [], $name);
                        $manifest = $version->getAttribute('pipeline_manifest');
                        $descriptions = is_array($manifest) ? ($manifest['field_descriptions'] ?? []) : [];
                        if ($version->version_number > 1) {
                            $columns = collect($sourceRows)->flatMap(fn (array $row): array => array_keys($row['record']))->unique()->all();
                            $missing = array_diff($columns, array_column($descriptions, 'name'));
                            if ($missing !== []) {
                                throw ValidationException::withMessages(['inputs' => $name.': Corrected source columns need meaning descriptions: '.implode(', ', $missing).'. Collect a fully described correction before processing.']);
                            }
                            $previousReady = $version->edition->versions()->where('version_number', '<', $version->version_number)->where('status', 'READY')->latest('version_number')->first();
                            if ($previousReady !== null) {
                                $currentKinds = $this->fieldKinds($sourceRows);
                                try {
                                    $originalKinds = $this->fieldKinds($this->warehouse->processingRecords($actor, $previousReady));
                                } catch (AuthorizationException|HttpException|ValidationException) {
                                    $missingTypes = array_diff(array_keys($currentKinds), array_column($input['required_fields'] ?? [], 'name'));
                                    if ($missingTypes !== []) {
                                        throw ValidationException::withMessages(['inputs' => $name.': The earlier version cannot be inspected to verify field type changes. Ask a manager to declare types for corrected fields: '.implode(', ', $missingTypes).'.']);
                                    }
                                    $originalKinds = [];
                                }
                                foreach ($currentKinds as $field => $kind) {
                                    if (isset($originalKinds[$field]) && $originalKinds[$field] !== $kind) {
                                        $requirement = collect($input['required_fields'] ?? [])->firstWhere('name', $field);
                                        if ($requirement === null || ! in_array($requirement['type'], $kind === 'numeric' ? ['integer', 'decimal'] : [$kind], true)) {
                                            throw ValidationException::withMessages(['inputs' => $name.': Corrected '.$field.' changed from '.$originalKinds[$field].' to '.$kind.'. Ask a manager to declare its new type in a new workflow before rerunning.']);
                                        }
                                    }
                                }
                            }
                            foreach ($version->edition->versions()->where('version_number', '<', $version->version_number)->lazyById(200) as $previous) {
                                $priorManifest = $previous->getAttribute('pipeline_manifest');
                                $priorFields = is_array($priorManifest) ? ($priorManifest['field_descriptions'] ?? []) : [];
                                foreach ($priorFields as $priorField) {
                                    $declared = collect($descriptions)->firstWhere('name', $priorField['name']);
                                    if ($declared === null) {
                                        continue;
                                    }
                                    foreach (['unit', 'currency'] as $attribute) {
                                        if (filled($priorField[$attribute] ?? null) && blank($declared[$attribute] ?? null)) {
                                            $requirement = collect($input['required_fields'] ?? [])->firstWhere('name', $priorField['name']);
                                            if ($id !== ($input['default_version_id'] ?? null) || $requirement === null || ! array_key_exists($attribute, $requirement) || ($requirement[$attribute] ?? null) !== ($declared[$attribute] ?? null)) {
                                                throw ValidationException::withMessages(['inputs' => $name.': Corrected '.$priorField['name'].' dropped '.$attribute.'. Ask a manager to bind this version and explicitly declare '.$attribute.' as null in its required fields before rerunning.']);
                                            }
                                        }
                                    }
                                }
                                if (! isset($input['default_version_id']) && $priorFields !== $descriptions) {
                                    throw ValidationException::withMessages(['inputs' => $name.': Source field meaning, units or currency changed. A manager must bind the corrected version in a new workflow before rerunning.']);
                                }
                            }
                        }
                        if (isset($input['default_version_id']) && $id !== $input['default_version_id']) {
                            $baseline = $this->warehouse->processingVersion($actor, $input['default_version_id']);
                            if ($baseline->warehouse_dataset_edition_id === $version->warehouse_dataset_edition_id) {
                                $baselineManifest = $baseline->getAttribute('pipeline_manifest');
                                $baselineDescriptions = is_array($baselineManifest) ? ($baselineManifest['field_descriptions'] ?? []) : [];
                                if ($baselineDescriptions !== $descriptions) {
                                    throw ValidationException::withMessages(['inputs' => $name.': Source field meaning, units or currency changed since the configured edition version. Ask a manager to resolve the contract or mapping in a new workflow version before rerunning.']);
                                }
                            }
                        }
                        foreach ($input['required_fields'] ?? [] as $required) {
                            foreach (['meaning', 'unit', 'currency'] as $attribute) {
                                if (! array_key_exists($attribute, $required)) {
                                    continue;
                                }
                                $declared = collect($descriptions)->firstWhere('name', $required['name']);
                                if (($declared[$attribute] ?? null) !== $required[$attribute]) {
                                    throw ValidationException::withMessages(['inputs' => 'Warehouse version #'.$id.' has no verified field meaning or units matching '.$required['name'].' '.$attribute.'. Ask a manager to update the workflow or correct the source description before rerunning.']);
                                }
                            }
                        }
                        $entry['checksum'] = $version->checksum;
                        if ($version->version_number > 1 && $descriptions === []) {
                            throw ValidationException::withMessages(['inputs' => $name.': This corrected edition has no declared field meaning, units or currency. Collect a described correction and ask a manager to bind it in a new workflow before processing.']);
                        }
                    } else {
                        $dataset = $this->exchange->processingInput($actor, $id);
                        if (! isset($input['default_version_id']) && $dataset->version_number > 1) {
                            $this->exchange->ensureStableEditionContract($actor, $dataset);
                        }
                        if (isset($input['default_version_id']) && $id !== $input['default_version_id']) {
                            $baseline = $this->exchange->processingInput($actor, $input['default_version_id']);
                            if (($baseline->metadata['dataset_key'] ?? null) === ($dataset->metadata['dataset_key'] ?? null)
                                && ($baseline->metadata['coverage'] ?? null) === ($dataset->metadata['coverage'] ?? null)
                                && ($baseline->metadata['fields'] ?? []) !== ($dataset->metadata['fields'] ?? [])) {
                                throw ValidationException::withMessages(['inputs' => $name.': Exchange field structure, meaning, units or currency changed since the configured version. Ask a manager to update the workflow contract or mapping before rerunning.']);
                            }
                        }
                        $entry['checksum'] = hash('sha256', json_encode($dataset->records, JSON_THROW_ON_ERROR));
                        $this->exchange->validateProcessingRequirements($actor, $dataset, $input['required_fields'] ?? []);
                        $this->validateInputFields($dataset->records, $input['required_fields'] ?? [], $name);
                    }
                    $entry['status'] = 'available';
                    $entry['message'] = 'Ready for processing.';
                } catch (AuthorizationException|HttpException $exception) {
                    $entry['status'] = 'restricted';
                    $entry['message'] = 'Input access is restricted.';
                } catch (ModelNotFoundException) {
                    $entry['message'] = 'Version is unavailable.';
                } catch (ValidationException $exception) {
                    $entry['status'] = 'incompatible';
                    $entry['message'] = implode(' ', array_merge(...array_values($exception->errors())));
                }
            }
            $resolved[$name] = $entry;
        }
        if (collect($resolved)->every(fn (array $input): bool => $input['status'] === 'available')) {
            $resolved = $this->preflightJoins($actor, $workflow, $resolved);
        }

        return $resolved;
    }

    /** @param array<string, array<string, mixed>> $resolved @return array<string, array<string, mixed>> */
    private function preflightJoins(User $actor, ProcessingWorkflow $workflow, array $resolved): array
    {
        if (! collect($workflow->steps)->contains('type', 'join')) {
            return $resolved;
        }
        $fields = [];
        $directRows = [];
        foreach ($resolved as $name => $input) {
            try {
                $directRows[$name] = $input['source'] === 'warehouse'
                    ? array_column($this->warehouse->processingRecords($actor, $this->warehouse->processingVersion($actor, $input['version_id'])), 'record')
                    : array_column($this->exchange->processingRecords($actor, $input['version_id'], $input['checksum']), 'data');
                $fields[$name] = array_values(array_unique(array_merge(...array_map('array_keys', $directRows[$name]))));
            } catch (AuthorizationException|HttpException) {
                $resolved[$name]['status'] = 'restricted';
                $resolved[$name]['message'] = 'Input access changed during inspection.';

                return $resolved;
            } catch (ValidationException $exception) {
                $resolved[$name]['status'] = 'incompatible';
                $resolved[$name]['message'] = implode(' ', array_merge(...array_values($exception->errors())));

                return $resolved;
            }
        }
        foreach ($workflow->steps as $step) {
            $sourceFields = $fields[$step['input']];
            if ($step['type'] === 'map') {
                $fields[$step['output']] = array_column($step['mapping']['fields'], 'target');
            } elseif ($step['type'] === 'aggregate') {
                $fields[$step['output']] = [...$step['group_by'], $step['value_field']];
            } elseif ($step['type'] === 'union') {
                $fields[$step['output']] = $sourceFields;
            } elseif ($step['type'] === 'join') {
                foreach ([$step['input'] => $step['left_field'], $step['with'] => $step['right_field']] as $name => $field) {
                    if (isset($resolved[$name]) && $resolved[$name]['source'] === 'exchange') {
                        try {
                            $this->exchange->validateJoinKeyMeaning($actor, $resolved[$name]['version_id'], $field, $step['key_meaning']);
                        } catch (AuthorizationException|HttpException) {
                            $resolved[$name]['status'] = 'restricted';
                            $resolved[$name]['message'] = 'Input access changed during inspection.';

                            return $resolved;
                        } catch (ValidationException $exception) {
                            $resolved[$name]['status'] = 'incompatible';
                            $resolved[$name]['message'] = implode(' ', array_merge(...array_values($exception->errors())));

                            return $resolved;
                        }
                    } elseif (isset($resolved[$name]) && $resolved[$name]['source'] === 'warehouse') {
                        $version = $this->warehouse->processingVersion($actor, $resolved[$name]['version_id']);
                        $manifest = $version->getAttribute('pipeline_manifest');
                        $description = collect(is_array($manifest) ? ($manifest['field_descriptions'] ?? []) : [])->firstWhere('name', $field);
                        if ($description !== null && $description['meaning'] !== $step['key_meaning']) {
                            $resolved[$name]['status'] = 'incompatible';
                            $resolved[$name]['message'] = 'Warehouse join field '.$field.' has a different meaning from the manager-declared key. Choose compatible inputs or reconfigure the mapping.';

                            return $resolved;
                        }
                    }
                }
                $referenceFields = $fields[$step['with']];
                $required = [$step['right_field'], ...array_column($step['select'], 'field')];
                $missingLeft = array_diff([$step['left_field']], $sourceFields);
                $missingRight = array_diff($required, $referenceFields);
                $collisions = array_intersect(array_column($step['select'], 'as'), $sourceFields);
                if ($missingLeft !== [] || $missingRight !== [] || $collisions !== []) {
                    $name = $missingRight !== [] && isset($resolved[$step['with']]) ? $step['with'] : (isset($resolved[$step['input']]) ? $step['input'] : array_key_first($resolved));
                    $resolved[$name]['status'] = 'incompatible';
                    $resolved[$name]['message'] = 'Join '.$step['output'].' needs available fields. Missing first: '.(implode(', ', $missingLeft) ?: 'none').'; missing reference: '.(implode(', ', $missingRight) ?: 'none').'; duplicate output: '.(implode(', ', $collisions) ?: 'none').'.';

                    return $resolved;
                }
                foreach ([$step['input'] => [$step['left_field']], $step['with'] => $required] as $name => $requiredFields) {
                    foreach ($directRows[$name] ?? [] as $index => $row) {
                        foreach ($requiredFields as $field) {
                            if (! array_key_exists($field, $row) || ! is_scalar($row[$field]) || $row[$field] === '') {
                                $resolved[$name]['status'] = 'incompatible';
                                $resolved[$name]['message'] = 'Join row '.($index + 1).' needs a non-empty '.$field.'.';

                                return $resolved;
                            }
                        }
                    }
                }
                $fields[$step['output']] = [...$sourceFields, ...array_column($step['select'], 'as')];
                if (isset($directRows[$step['input']], $directRows[$step['with']])) {
                    $keys = [];
                    foreach ($directRows[$step['with']] as $row) {
                        $value = $row[$step['right_field']] ?? null;
                        if (! is_scalar($value) || $value === '' || isset($keys[get_debug_type($value).':'.(string) $value])) {
                            $resolved[$step['with']]['status'] = 'incompatible';
                            $resolved[$step['with']]['message'] = 'Reference join keys must be non-empty and unique.';

                            return $resolved;
                        }
                        $keys[get_debug_type($value).':'.(string) $value] = true;
                    }
                    foreach ($directRows[$step['input']] as $row) {
                        $value = $row[$step['left_field']] ?? null;
                        if (! is_scalar($value) || ! isset($keys[get_debug_type($value).':'.(string) $value])) {
                            $resolved[$step['input']]['status'] = 'incompatible';
                            $resolved[$step['input']]['message'] = 'A first-input join key has no reference match.';

                            return $resolved;
                        }
                    }
                }
            }
        }

        return $resolved;
    }

    /** @param array<int, array<string, mixed>> $rows @param array<int, array<string, mixed>> $requirements */
    private function validateInputFields(array $rows, array $requirements, string $name): void
    {
        foreach ($rows as $index => $row) {
            foreach ($requirements as $field) {
                $value = $row['data'][$field['name']] ?? null;
                $valid = match ($field['type']) {
                    'string' => is_string($value),
                    'integer' => is_scalar($value) && filter_var($value, FILTER_VALIDATE_INT) !== false,
                    'decimal' => is_scalar($value) && is_numeric($value),
                    'boolean' => is_bool($value),
                    default => false,
                };
                if (! $valid) {
                    throw ValidationException::withMessages(['inputs' => $name.' row '.($index + 1).' needs '.$field['name'].' ('.$field['type'].').']);
                }
            }
        }
    }

    /** @param array<int, array{record: array<string, mixed>}> $rows @return array<string, string> */
    private function fieldKinds(array $rows): array
    {
        $values = [];
        foreach ($rows as $row) {
            foreach ($row['record'] as $field => $value) {
                $values[$field][] = $value;
            }
        }

        return array_map(static function (array $fieldValues): string {
            if (collect($fieldValues)->every(fn (mixed $value): bool => is_bool($value))) {
                return 'boolean';
            }

            return collect($fieldValues)->every(fn (mixed $value): bool => is_scalar($value) && is_numeric($value)) ? 'numeric' : 'string';
        }, $values);
    }

    /** @param array<int, array<string, mixed>> $left @param array<int, array<string, mixed>> $right @param array<string, mixed> $step @return array<int, array<string, mixed>> */
    private function join(array $left, array $right, array $step): array
    {
        $lookup = [];
        foreach ($right as $index => $row) {
            $value = $row['data'][$step['right_field']] ?? null;
            if (! is_scalar($value) || $value === '') {
                throw ValidationException::withMessages(['steps' => 'Reference row '.($index + 1).' has no valid '.$step['right_field'].'.']);
            }
            $key = get_debug_type($value).':'.(string) $value;
            if (isset($lookup[$key])) {
                throw ValidationException::withMessages(['steps' => 'Reference key '.$step['right_field'].' is not unique.']);
            }
            $lookup[$key] = $row;
        }
        $joined = [];
        foreach ($left as $index => $row) {
            $value = $row['data'][$step['left_field']] ?? null;
            $match = is_scalar($value) ? ($lookup[get_debug_type($value).':'.(string) $value] ?? null) : null;
            if ($match === null) {
                throw ValidationException::withMessages(['steps' => 'Input row '.($index + 1).' has no reference match for '.$step['left_field'].'.']);
            }
            $data = $row['data'];
            foreach ($step['select'] as $selection) {
                if (array_key_exists($selection['as'], $data) || ! array_key_exists($selection['field'], $match['data']) || ! is_scalar($match['data'][$selection['field']])) {
                    throw ValidationException::withMessages(['steps' => 'Reference field '.$selection['field'].' is missing, invalid or collides with '.$selection['as'].'.']);
                }
                $data[$selection['as']] = $match['data'][$selection['field']];
            }
            $joined[] = ['data' => $data, 'lineage' => [...$row['lineage'], ...$match['lineage']]];
        }

        return $joined;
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

    /** @param array<int, array{data: array<string, mixed>, lineage: array<int, array<string, mixed>>}> $first @param array<int, array{data: array<string, mixed>, lineage: array<int, array<string, mixed>>}> $second @return array<int, array<string, mixed>> */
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
        if ($first !== [] && $second !== []) {
            $firstKinds = $this->fieldKinds(array_map(fn (array $row): array => ['record' => $row['data']], $first));
            $secondKinds = $this->fieldKinds(array_map(fn (array $row): array => ['record' => $row['data']], $second));
            foreach ($firstKinds as $field => $kind) {
                if ($kind !== ($secondKinds[$field] ?? null)) {
                    throw ValidationException::withMessages(['steps' => 'Combined input field '.$field.' has incompatible value types. Configure a mapping before combining these versions.']);
                }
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
