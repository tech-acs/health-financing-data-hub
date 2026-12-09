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
    public function __construct(private readonly WarehouseCollectionService $warehouse, private readonly GeographyScopeResolver $geographies, private readonly ExchangeDatasetService $exchange, private readonly ProcessingMappingService $mappings, private readonly DatasetDependencyService $dependencies, private readonly ProcessingFieldSemantics $fieldSemantics, private readonly TextPdfTableExtractor $pdfExtractor) {}

    /** @param array<string, mixed> $definition */
    public function configure(User $actor, array $definition): ProcessingWorkflow
    {
        $this->authorizeManager($actor);
        $data = Validator::make($definition, [
            'name' => ['required', 'string', 'max:255'],
            'inputs' => ['required', 'array', 'min:1', 'max:5'],
            'inputs.*.name' => ['required', 'alpha_dash', 'max:50'],
            'inputs.*.default_version_id' => ['nullable', 'integer'],
            'inputs.*.source' => ['sometimes', Rule::in(['warehouse'])],
            'inputs.*.required_fields' => ['sometimes', 'array'],
            'inputs.*.required_fields.*.name' => ['required', 'string', 'max:100'],
            'inputs.*.required_fields.*.type' => ['required', Rule::in(['string', 'integer', 'decimal', 'boolean'])],
            'inputs.*.required_fields.*.meaning' => ['sometimes', 'string', 'max:500'],
            'inputs.*.required_fields.*.unit' => ['nullable', 'string', 'max:100'],
            'inputs.*.required_fields.*.currency' => ['nullable', 'string', 'max:20'],
            'steps' => ['required', 'array', 'min:1', 'max:10'],
            'steps.*.type' => ['required', Rule::in(['aggregate', 'union', 'map', 'join', 'check', 'convert_unit', 'extract_pdf'])],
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
            'steps.*.value_field' => ['required_if:steps.*.type,aggregate,convert_unit', 'string', 'max:100'],
            'steps.*.geography_field' => ['sometimes', 'string', 'max:100'],
            'steps.*.target_level' => ['nullable', Rule::enum(GeographyLevel::class)],
            'steps.*.required_fields' => ['sometimes', 'array', 'max:20'],
            'steps.*.required_fields.*' => ['required', 'string', 'max:100'],
            'steps.*.unique_by' => ['sometimes', 'array', 'max:5'],
            'steps.*.unique_by.*' => ['required', 'string', 'max:100'],
            'steps.*.allowed_field' => ['required_with:steps.*.allowed_values', 'string', 'max:100'],
            'steps.*.allowed_values' => ['required_with:steps.*.allowed_field', 'array', 'min:1', 'max:100'],
            'steps.*.allowed_values.*' => ['required', 'string', 'max:100'],
            'steps.*.severity' => ['required_if:steps.*.type,check', Rule::in(['warning', 'blocking'])],
            'steps.*.source_unit' => ['required_if:steps.*.type,convert_unit', 'string', 'max:100'],
            'steps.*.target_unit' => ['required_if:steps.*.type,convert_unit', 'string', 'max:100'],
            'steps.*.target_field' => ['required_if:steps.*.type,convert_unit', 'string', 'max:100'],
            'steps.*.factor' => ['required_if:steps.*.type,convert_unit', 'string', 'max:60', 'regex:/^\d+(?:\.\d+)?$/'],
            'steps.*.detection' => ['sometimes', 'in:auto'],
            'steps.*.page' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'steps.*.last_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'steps.*.first_line' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'steps.*.last_line' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'steps.*.columns' => ['required_if:steps.*.type,extract_pdf', 'array', 'min:1', 'max:20'],
            'steps.*.columns.*' => ['required', 'string', 'max:100', 'distinct'],
            'steps.*.page_lines' => ['sometimes', 'array', 'max:10'],
            'steps.*.page_lines.*' => ['required', 'array:page,first_line,last_line'],
            'steps.*.page_lines.*.page' => ['required', 'integer', 'min:1', 'max:200'],
            'steps.*.page_lines.*.first_line' => ['required', 'integer', 'min:1', 'max:500'],
            'steps.*.page_lines.*.last_line' => ['required', 'integer', 'min:1', 'max:500'],
            'outputs' => ['required', 'array', 'min:1'],
            'outputs.*' => ['required', 'string', 'distinct'],
            'exchange' => ['sometimes', 'array'],
            'exchange.*.dataset_key' => ['required', 'alpha_dash', 'max:100'],
            'exchange.*.name' => ['required', 'string', 'max:255'],
            'exchange.*.coverage' => ['required', 'string', 'max:100'],
            'exchange.*.requires_review' => ['sometimes', 'boolean'],
            'exchange.*.fields' => ['required', 'array', 'min:1'],
            'exchange.*.fields.*.name' => ['required', 'string', 'max:100'],
            'exchange.*.fields.*.type' => ['required', Rule::in(['string', 'integer', 'decimal', 'boolean'])],
            'exchange.*.fields.*.meaning' => ['required', 'string', 'max:500'],
            'exchange.*.fields.*.unit' => ['nullable', 'string', 'max:100'],
            'exchange.*.fields.*.currency' => ['nullable', 'string', 'max:20'],
            'exchange.*.handoff' => ['sometimes', 'array:kind,source_id,source_name,data_type,collection_method,guide_status'],
            'exchange.*.handoff.kind' => ['required_with:exchange.*.handoff', 'in:hapt'],
            'exchange.*.handoff.source_id' => ['required_with:exchange.*.handoff', 'integer'],
            'exchange.*.handoff.source_name' => ['required_with:exchange.*.handoff', 'string', 'max:255'],
            'exchange.*.handoff.data_type' => ['required_with:exchange.*.handoff', 'string', 'max:100'],
            'exchange.*.handoff.collection_method' => ['required_with:exchange.*.handoff', 'string', 'max:100'],
            'exchange.*.handoff.guide_status' => ['required_with:exchange.*.handoff', 'in:unverified'],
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
            if (count(array_unique(array_column($input['required_fields'] ?? [], 'name'))) !== count($input['required_fields'] ?? [])) {
                throw ValidationException::withMessages(['inputs' => 'Required field names must be distinct.']);
            }
        }
        foreach ($data['steps'] as $position => &$step) {
            if ($step['type'] === 'check') {
                $step['required_fields'] ??= [];
            }
            if (in_array($step['type'], ['union', 'join'], true) && blank($step['with'] ?? null)) {
                throw ValidationException::withMessages(['steps' => 'Union and join steps require a named second input.']);
            }
            if ($step['type'] === 'aggregate' && (count(array_unique($step['group_by'])) !== count($step['group_by']) || in_array($step['value_field'], $step['group_by'], true))) {
                throw ValidationException::withMessages(['steps' => 'Group fields must be distinct from the value field.']);
            }
            if ($step['type'] === 'check' && (
                ($step['required_fields'] === [] && ($step['unique_by'] ?? []) === [] && ! isset($step['allowed_field']))
                || count(array_unique($step['required_fields'])) !== count($step['required_fields'])
                || count(array_unique($step['unique_by'] ?? [])) !== count($step['unique_by'] ?? [])
                || count(array_unique($step['allowed_values'] ?? [])) !== count($step['allowed_values'] ?? [])
            )) {
                throw ValidationException::withMessages(['steps' => 'Declare at least one check with distinct field names and allowed values.']);
            }
            if ($step['type'] === 'convert_unit' && (
                $step['value_field'] === $step['target_field']
                || $step['source_unit'] === $step['target_unit']
                || BigDecimal::of($step['factor'])->isLessThanOrEqualTo(0)
            )) {
                throw ValidationException::withMessages(['steps' => 'Conversion requires a new target field, different units, and a positive factor.']);
            }
            if ($step['type'] === 'extract_pdf') {
                if (($step['detection'] ?? null) === 'auto') {
                    if ($position !== 0 || count($data['inputs']) !== 1 || $step['input'] !== $data['inputs'][0]['name']
                        || count($step['columns']) < 2 || array_intersect(['page', 'last_page', 'first_line', 'last_line', 'page_lines'], array_keys($step)) !== []) {
                        throw ValidationException::withMessages(['steps' => 'Automatic PDF extraction keeps document coordinates on the run, with one PDF input and at least two declared columns.']);
                    }

                    $available[$step['output']] = true;

                    continue;
                }
                if (! isset($step['page'], $step['first_line'], $step['last_line'])) {
                    throw ValidationException::withMessages(['steps' => 'Historical PDF extraction requires a page and data-line range.']);
                }
                $lastPage = $step['last_page'] ?? $step['page'];
                $pageLines = [];
                foreach ($step['page_lines'] ?? [] as $selection) {
                    if ($selection['page'] < $step['page'] || $selection['page'] > $lastPage
                        || isset($pageLines[$selection['page']]) || $selection['last_line'] < $selection['first_line']) {
                        throw ValidationException::withMessages(['steps' => 'Each page override must select one valid range on a distinct page within the PDF page selection.']);
                    }
                    $pageLines[$selection['page']] = $selection;
                }
                $totalLines = 0;
                for ($page = $step['page']; $page <= $lastPage; $page++) {
                    $selection = $pageLines[$page] ?? $step;
                    $totalLines += $selection['last_line'] - $selection['first_line'] + 1;
                }
                if ($position !== 0 || count($data['inputs']) !== 1
                    || $step['input'] !== $data['inputs'][0]['name'] || $step['last_line'] < $step['first_line']
                    || $lastPage < $step['page'] || $lastPage - $step['page'] >= 10 || $totalLines > 200) {
                    throw ValidationException::withMessages(['steps' => 'PDF extraction must be first, use one PDF input, and select at most 10 pages and 200 lines in total.']);
                }
            }
            if (isset($step['geography_field']) && ($step['type'] !== 'aggregate' || ! isset($step['target_level']) ||
                ! in_array('geography', $step['group_by'], true) || $step['geography_field'] === $step['value_field'] ||
                ($step['geography_field'] !== 'geography' && in_array($step['geography_field'], $step['group_by'], true)))) {
                throw ValidationException::withMessages(['steps' => 'A mapped geography column requires a geographic aggregate and cannot also be a value or group field.']);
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
        if (count(array_filter($data['steps'], fn (array $item): bool => $item['type'] === 'extract_pdf')) > 1) {
            throw ValidationException::withMessages(['steps' => 'A workflow may extract one PDF table.']);
        }
        foreach ($data['outputs'] as $output) {
            if (! in_array($output, array_column($data['steps'], 'output'), true)) {
                throw ValidationException::withMessages(['outputs' => 'Selected outputs must be produced by a step.']);
            }
        }
        foreach ($data['exchange'] ?? [] as $output => $contract) {
            $data['exchange'][$output]['dataset_key'] = mb_strtolower($contract['dataset_key']);
            if (! in_array($output, $data['outputs'], true) || count(array_unique(array_column($contract['fields'], 'name'))) !== count($contract['fields'])) {
                throw ValidationException::withMessages(['exchange' => 'Every Data warehouse contract must describe one selected output with distinct fields.']);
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
            if ($key === 'pdf_selection' && ($workflow->steps[0]['detection'] ?? null) === 'auto') {
                continue;
            }
            if (! is_string($key) || ! is_scalar($value) || mb_strlen($key) > 100) {
                throw ValidationException::withMessages(['parameters' => 'Parameters must be named scalar values.']);
            }
        }
        $pinned = [];
        $records = [];
        foreach ($resolved as $name => $input) {
            $versionId = $input['version_id'];
            $version = $this->warehouse->processingVersion($actor, $versionId);
            $this->warehouse->authorizeProcessing($actor, $version);
            $pinned[$name] = ['source' => 'warehouse', 'version_id' => $versionId, 'checksum' => $version->checksum];
        }
        $configuration = $workflow->only(['name', 'version', 'inputs', 'steps', 'outputs', 'exchange']);
        if (($workflow->steps[0]['detection'] ?? null) === 'auto') {
            $step = $workflow->steps[0];
            $version = $this->warehouse->processingVersion($actor, $pinned[$step['input']]['version_id']);
            $configuration['steps'][0] = $this->resolvePdfSelection($actor, $version, $step, $parameters['pdf_selection'] ?? null);
        }
        $run = ProcessingRun::create(['processing_workflow_id' => $workflow->id, 'executed_by_user_id' => $actor->id,
            'country_code' => $actor->country_code, 'status' => 'RUNNING', 'configuration' => $configuration,
            'inputs' => $pinned, 'parameters' => $parameters, 'processor_versions' => ['aggregate' => '1.0.0', 'union' => '1.0.0', 'map' => '1.0.0', 'join' => '1.0.0', 'check' => '1.0.0', 'convert_unit' => '1.0.0', 'extract_pdf' => '1.0.0'], 'results' => [], 'findings' => []]);
        foreach ($pinned as $input) {
            $this->dependencies->record($run->country_code, $input['source'], $input['version_id'], 'processing_run', $run->id);
        }
        try {
            $fieldsByNode = [];
            foreach ($pinned as $name => $input) {
                $version = $this->warehouse->processingVersion($actor, $input['version_id']);
                if ($version->format === 'PDF') {
                    $records[$name] = [];
                    $fieldsByNode[$name] = [];

                    continue;
                }
                $sourceRows = $this->warehouse->processingRecords($actor, $version);
                $records[$name] = array_map(fn (array $source, int $index): array => ['data' => $source['record'],
                    'lineage' => [['version_id' => $version->id, 'row' => $index + 1, 'payload_locator' => $source['locator']]]], $sourceRows, array_keys($sourceRows));
                $manifest = $version->getAttribute('pipeline_manifest');
                $fieldsByNode[$name] = is_array($manifest) ? ($manifest['field_descriptions'] ?? []) : [];
                $this->validateInputFields($records[$name], collect($workflow->inputs)->firstWhere('name', $name)['required_fields'] ?? [], $name);
            }
            $run->update(['results' => $records]);

            return $this->finishSteps($actor, $run, $configuration['steps'], $records, $fieldsByNode);
        } catch (ValidationException $exception) {
            $run->update(['status' => 'FAILED', 'findings' => [...$run->findings, ...$exception->errors()]]);
        } catch (AuthorizationException) {
            $run->update(['status' => 'FAILED', 'findings' => [...$run->findings, 'inputs' => ['Transformation authorization changed during execution. Request access before retrying.']]]);
        } catch (Throwable $exception) {
            $run->update(['status' => 'FAILED', 'findings' => [...$run->findings, 'processing' => ['Processing could not finish. Check the input file and configured fields; contact support with run #'.$run->id.' if the problem persists.']]]);
            report($exception);
        }

        return $run->refresh();
    }

    /** @param array<string, mixed> $step @return array<string, mixed> */
    private function resolvePdfSelection(User $actor, WarehouseDatasetVersion $version, array $step, mixed $selection): array
    {
        if (! is_array($selection)) {
            throw ValidationException::withMessages(['pdf_selection' => 'Select the PDF page and inspect its table candidates before starting.']);
        }
        $data = Validator::make($selection, [
            'page' => ['required', 'integer', 'min:1', 'max:200'],
            'last_page' => ['required', 'integer', 'min:1', 'max:200'],
            'choices' => ['required', 'array', 'max:10'],
            'skip_headers' => ['sometimes', 'array', 'max:10'],
        ])->validate();
        $first = (int) $data['page'];
        $last = (int) $data['last_page'];
        if ($last < $first || $last - $first >= 10
            || count($data['choices']) !== $last - $first + 1
            || count($data['skip_headers'] ?? []) > $last - $first + 1) {
            throw ValidationException::withMessages(['pdf_selection' => 'Select a table candidate on each of at most 10 consecutive pages.']);
        }
        $ranges = [];
        $total = 0;
        for ($page = $first; $page <= $last; $page++) {
            $choice = $data['choices'][$page] ?? null;
            $skip = $data['skip_headers'][$page] ?? false;
            if (filter_var($choice, FILTER_VALIDATE_INT) === false || ! is_bool($skip)) {
                throw ValidationException::withMessages(['pdf_selection' => 'Choose one detected table and confirm its header setting on every page.']);
            }
            $candidates = $this->pdfExtractor->candidates($actor, $version, $page, count($step['columns']));
            $candidate = $candidates[(int) $choice] ?? null;
            if ($candidate === null) {
                throw ValidationException::withMessages(['pdf_selection' => 'A selected table is no longer available on PDF page '.$page.'. Inspect the page again.']);
            }
            $range = ['page' => $page, 'first_line' => $candidate['first_line'] + (int) $skip, 'last_line' => $candidate['last_line']];
            if ($range['first_line'] > $range['last_line']) {
                throw ValidationException::withMessages(['pdf_selection' => 'The chosen table has no rows after its header.']);
            }
            $total += $range['last_line'] - $range['first_line'] + 1;
            $ranges[] = $range;
        }
        if ($total > 200) {
            throw ValidationException::withMessages(['pdf_selection' => 'Select at most 200 data rows for one extraction.']);
        }

        return [...$step, 'page' => $first, 'last_page' => $last,
            'first_line' => $ranges[0]['first_line'], 'last_line' => $ranges[0]['last_line'],
            'page_lines' => $ranges];
    }

    /** @param array<int, array<string, mixed>> $steps @param array<string, mixed> $records @param array<string, mixed> $fieldsByNode */
    private function finishSteps(User $actor, ProcessingRun $run, array $steps, array $records, array $fieldsByNode): ProcessingRun
    {
        try {
            foreach ($steps as $step) {
                if ($step['type'] === 'extract_pdf') {
                    $input = $run->inputs[$step['input']];
                    $version = $this->warehouse->processingVersion($actor, $input['version_id']);
                    $records[$step['output']] = $this->pdfExtractor->extract($actor, $version, $step);
                    $run->update(['results' => $records, 'status' => 'AWAITING_VERIFICATION']);

                    return $run->refresh();
                }
                foreach ($run->inputs as $input) {
                    $this->warehouse->authorizeProcessing($actor, $this->warehouse->processingVersion($actor, $input['version_id']));
                }
                $fieldsByNode[$step['output']] = $this->fieldSemantics->advance($fieldsByNode, $step);
                $records[$step['output']] = match ($step['type']) {
                    'union' => $this->union($records[$step['input']], $records[$step['with']]),
                    'map' => $this->map($records[$step['input']], $step),
                    'aggregate' => $this->aggregate($records[$step['input']], $step),
                    'join' => $this->join($records[$step['input']], $records[$step['with']], $step),
                    'check' => $records[$step['input']],
                    'convert_unit' => $this->convertUnit($records[$step['input']], $step),
                };
                $run->update(['results' => $records]);
                if ($step['type'] === 'check') {
                    [$messages, $hasViolations] = $this->checkRows($records[$step['output']], $step);
                    $findingKey = $hasViolations ? 'check_warnings' : 'checks';
                    $run->update(['findings' => [...$run->findings, $findingKey => [...($run->findings[$findingKey] ?? []), ...$messages]]]);
                    if ($hasViolations && $step['severity'] === 'blocking') {
                        $run->update(['status' => 'FAILED']);

                        return $run->refresh();
                    }
                }
            }
            $this->exchange->admit($actor, $run);
            $run->update(['status' => 'SUCCEEDED']);
        } catch (ValidationException $exception) {
            $run->update(['status' => 'FAILED', 'findings' => [...$run->findings, ...$exception->errors()]]);
        } catch (AuthorizationException) {
            $run->update(['status' => 'FAILED', 'findings' => [...$run->findings, 'inputs' => ['Transformation authorization changed during execution. Request access before retrying.']]]);
        } catch (Throwable $exception) {
            $run->update(['status' => 'FAILED', 'findings' => [...$run->findings, 'processing' => ['Processing could not finish. Check the input file and configured fields; contact support with run #'.$run->id.' if the problem persists.']]]);
            report($exception);
        }

        return $run->refresh();
    }

    public function verifyPdfExtraction(User $actor, ProcessingRun $run): ProcessingRun
    {
        $this->authorizeUser($actor);
        abort_unless($run->executed_by_user_id === $actor->id && $run->country_code === $actor->country_code, 403);
        $run = DB::transaction(function () use ($run, $actor): ProcessingRun {
            $locked = ProcessingRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'AWAITING_VERIFICATION') {
                throw ValidationException::withMessages(['verification' => 'Only a pending PDF extraction can be verified once.']);
            }
            $locked->update(['status' => 'RUNNING', 'parameters' => [...$locked->parameters, 'verification' => [
                'by_user_id' => $actor->id, 'at' => now()->toIso8601String(),
                'candidate_checksum' => hash('sha256', json_encode($locked->results, JSON_THROW_ON_ERROR)),
            ]]]);

            return $locked;
        });
        try {
            $step = $run->configuration['steps'][0];
            $input = $run->inputs[$step['input']];
            $version = $this->warehouse->processingVersion($actor, $input['version_id']);
            $candidate = $this->pdfExtractor->extract($actor, $version, $step);
            if ($candidate !== $run->results[$step['output']]) {
                throw ValidationException::withMessages(['verification' => 'The PDF extraction changed since inspection. Start a new run.']);
            }
            $fields = [$step['input'] => []];
            $fields[$step['output']] = $this->fieldSemantics->advance($fields, $step);

            return $this->finishSteps($actor, $run, array_slice($run->configuration['steps'], 1), $run->results, $fields);
        } catch (ValidationException $exception) {
            $run->update(['status' => 'FAILED', 'findings' => [...$run->findings, ...$exception->errors()]]);
        } catch (AuthorizationException) {
            $run->update(['status' => 'FAILED', 'findings' => [...$run->findings, 'inputs' => ['Transformation authorization changed during verification.']]]);
        } catch (Throwable $exception) {
            $run->update(['status' => 'FAILED', 'findings' => [...$run->findings, 'processing' => ['PDF verification could not finish. Contact support with run #'.$run->id.'.']]]);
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
            $entry = ['source' => $source, 'version_id' => $id, 'status' => 'missing', 'message' => 'Bind a Data lake version before execution.'];
            if ($source !== 'warehouse') {
                $resolved[$name] = [...$entry, 'status' => 'incompatible', 'message' => 'Warehouse datasets cannot be used as processing inputs. Ask a manager to configure a new workflow using a Data lake version.'];

                continue;
            }
            if ($id !== null) {
                try {
                    $version = $this->warehouse->processingVersion($actor, $id);
                    $this->warehouse->authorizeProcessing($actor, $version);
                    $pdfInput = $workflow->steps[0]['type'] === 'extract_pdf';
                    if ($pdfInput !== ($version->format === 'PDF')) {
                        throw ValidationException::withMessages(['inputs' => $name.': Bind '.($pdfInput ? 'a preserved PDF' : 'a tabular lake version').' for this workflow.']);
                    }
                    if ($pdfInput) {
                        $entry['checksum'] = $version->checksum;
                        $entry['status'] = 'available';
                        $entry['message'] = 'Ready for PDF extraction.';
                        $resolved[$name] = $entry;

                        continue;
                    }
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
                        $previousReady = $version->edition->versions()->where('version_number', '<', $version->version_number)->whereIn('status', ['READY', 'PRESERVED'])->latest('version_number')->first();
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
                $directRows[$name] = array_column($this->warehouse->processingRecords($actor, $this->warehouse->processingVersion($actor, $input['version_id'])), 'record');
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
                    if (isset($resolved[$name])) {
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
     * @param  array{group_by: array<int, string>, value_field: string, target_level?: string, geography_field?: string}  $step
     * @return array<int, array<string, mixed>>
     */
    private function aggregate(array $rows, array $step): array
    {
        $groups = [];
        $resolvedGeographies = [];
        foreach ($rows as $index => $row) {
            $data = $row['data'];
            $geographyField = $step['geography_field'] ?? 'geography';
            $requiredFields = array_values(array_filter([...$step['group_by'], $step['value_field']], fn (string $field): bool => ! isset($step['target_level']) || $field !== 'geography'));
            if (isset($step['target_level'])) {
                $requiredFields[] = $geographyField;
            }
            foreach ($requiredFields as $field) {
                if (! array_key_exists($field, $data) || ! is_scalar($data[$field])) {
                    throw ValidationException::withMessages(['steps' => 'Row '.($index + 1).' is missing the configured field '.$field.'.']);
                }
            }
            if (isset($step['target_level'])) {
                if (! in_array('geography', $step['group_by'], true)) {
                    throw ValidationException::withMessages(['steps' => 'Geographic rollup requires geography among the group fields.']);
                }
                try {
                    $sourceCode = (string) $data[$geographyField];
                    $data['geography'] = $resolvedGeographies[$sourceCode] ??= $this->geographies->ancestorAtLevel($sourceCode, GeographyLevel::from($step['target_level']))->code;
                } catch (ModelNotFoundException) {
                    throw ValidationException::withMessages(['steps' => 'Row '.($index + 1).' cannot reach the configured geography level. Check the active geography hierarchy.']);
                }
            }
            $key = json_encode(array_map(fn (string $field): mixed => $data[$field], $step['group_by']), JSON_THROW_ON_ERROR);
            if (! isset($groups[$key])) {
                $groups[$key] = ['value' => BigDecimal::zero(), 'fields' => array_combine($step['group_by'], array_map(fn (string $field): mixed => $data[$field], $step['group_by'])), 'lineage' => []];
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
    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $step
     * @return array{0: list<string>, 1: bool}
     */
    private function checkRows(array $rows, array $step): array
    {
        if ($rows === []) {
            return [['No rows available to check; the declared checks could not run.'], true];
        }

        $violations = [];
        $seenKeys = [];
        foreach ($rows as $index => $row) {
            $number = $index + 1;
            $data = $row['data'];
            foreach ($step['required_fields'] as $field) {
                if (! array_key_exists($field, $data) || $data[$field] === null || (is_string($data[$field]) && trim($data[$field]) === '')) {
                    $violations['required field '.$field][] = $number;
                }
            }
            if (($step['unique_by'] ?? []) !== []) {
                $values = [];
                $complete = true;
                foreach ($step['unique_by'] as $field) {
                    if (! array_key_exists($field, $data) || ! is_scalar($data[$field]) || (is_string($data[$field]) && trim($data[$field]) === '')) {
                        $violations['missing or non-scalar unique key '.implode(', ', $step['unique_by'])][] = $number;
                        $complete = false;
                        break;
                    }
                    $values[] = $data[$field];
                }
                if ($complete) {
                    $key = json_encode($values, JSON_THROW_ON_ERROR);
                    if (isset($seenKeys[$key])) {
                        $violations['duplicate key '.implode(', ', $step['unique_by'])][] = $number;
                    } else {
                        $seenKeys[$key] = true;
                    }
                }
            }
            if (isset($step['allowed_field']) && (! array_key_exists($step['allowed_field'], $data)
                || ! is_scalar($data[$step['allowed_field']])
                || ! in_array((string) $data[$step['allowed_field']], $step['allowed_values'], true))) {
                $violations['value outside allowed list for '.$step['allowed_field']][] = $number;
            }
        }

        $label = 'Check '.$step['output'].' ('.$step['severity'].', '.count($rows).' rows)';
        if ($violations === []) {
            return [[$label.': declared checks passed.'], false];
        }

        $messages = [];
        foreach ($violations as $check => $rowNumbers) {
            $messages[] = $label.': '.$check.' — '.count($rowNumbers).' affected rows (e.g. '.implode(', ', array_slice($rowNumbers, 0, 5)).').';
        }

        return [$messages, true];
    }

    /** @param array<int, array<string, mixed>> $rows @param array<string, mixed> $step @return array<int, array<string, mixed>> */
    private function convertUnit(array $rows, array $step): array
    {
        $factor = BigDecimal::of($step['factor']);
        foreach ($rows as $index => &$row) {
            if (array_key_exists($step['target_field'], $row['data'])) {
                throw ValidationException::withMessages(['steps' => 'Row '.($index + 1).' already has the conversion target field '.$step['target_field'].'.']);
            }
            $value = $row['data'][$step['value_field']] ?? null;
            if (! is_string($value) && ! is_int($value)) {
                throw ValidationException::withMessages(['steps' => 'Row '.($index + 1).' needs a decimal '.$step['value_field'].' for conversion.']);
            }
            if (! preg_match('/^-?\d+(?:\.\d+)?$/D', (string) $value)) {
                throw ValidationException::withMessages(['steps' => 'Row '.($index + 1).' needs a decimal '.$step['value_field'].' for conversion.']);
            }
            $converted = (string) BigDecimal::of((string) $value)->multipliedBy($factor);
            $row['data'][$step['target_field']] = str_contains($converted, '.') ? rtrim(rtrim($converted, '0'), '.') : $converted;
        }
        unset($row);

        return $rows;
    }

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
