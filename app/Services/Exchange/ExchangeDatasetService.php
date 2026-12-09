<?php

namespace App\Services\Exchange;

use App\Models\ApplicationInstance;
use App\Models\BuiltInPipelineRun;
use App\Models\ExchangeAdmissionReview;
use App\Models\ExchangeDataset;
use App\Models\ExchangeDatasetEdition;
use App\Models\ExchangeDatasetRelationship;
use App\Models\ProcessingRun;
use App\Models\TabularPreparationRevision;
use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use App\Services\Processing\DatasetDependencyService;
use App\Services\Processing\PassThroughService;
use App\Services\Processing\ProcessingFieldSemantics;
use App\Services\Processing\StandardizationService;
use App\Services\Processing\TabularPreparationService;
use App\Services\Warehouse\WarehouseCollectionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ExchangeDatasetService
{
    public function __construct(private readonly WarehouseCollectionService $warehouse, private readonly DatasetDependencyService $dependencies, private readonly ProcessingFieldSemantics $fieldSemantics, private readonly TabularPreparationService $tabular, private readonly StandardizationService $standardization) {}

    private function admitStandardized(User $reviewer, ExchangeAdmissionReview $review): ExchangeDataset
    {
        $run = BuiltInPipelineRun::query()->whereKey($review->built_in_pipeline_run_id)->lockForUpdate()->firstOrFail();
        abort_unless($run->pipeline === 'standardize' && $run->status === 'SUCCEEDED' && $run->country_code === $reviewer->country_code
            && (app()->environment('local') || $run->executed_by_user_id !== $reviewer->id), 403);
        $input = $run->input->load('edition.series');
        $this->standardization->authorizeInput($reviewer, $input);
        if ($input->source_authorization_grant_id === null) {
            abort(403, 'Private lake inputs cannot be independently reviewed without a separate disclosure grant.');
        }
        $conditions = [$this->warehouse->exchangeConditions($reviewer, $input->id)];
        abort_unless($conditions === $review->access_conditions, 403);
        $runtime = $run->getAttribute('runtime');
        $runtimeInput = is_array($runtime) ? ($runtime['input'] ?? []) : [];
        $configuration = $run->getAttribute('configuration');
        $statistics = $run->getAttribute('statistics');
        $findings = $run->getAttribute('findings');
        if (! is_array($configuration) || ! is_array($statistics) || ! is_array($findings)) {
            throw ValidationException::withMessages(['admission' => 'The pinned candidate is unavailable.']);
        }
        if (($runtimeInput['disk'] ?? null) !== $input->storageDisk() || ($runtimeInput['path'] ?? null) !== $input->file_path
            || ! hash_equals($run->input_checksum, $input->checksum)
            || ! hash_equals($run->configuration_version, hash('sha256', json_encode($configuration, JSON_THROW_ON_ERROR)))
            || ! ($statistics['scan_complete'] ?? false) || $run->output === [] || $findings !== []) {
            throw ValidationException::withMessages(['admission' => 'The pinned candidate or its source is no longer eligible.']);
        }
        $stream = Storage::disk($input->storageDisk())->readStream($input->file_path);
        if (! is_resource($stream)) {
            throw ValidationException::withMessages(['admission' => 'The original is unavailable.']);
        }
        try {
            $hash = hash_init('sha256');
            $size = 0;
            while (! feof($stream)) {
                $chunk = fread($stream, 8192);
                if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                    throw ValidationException::withMessages(['admission' => 'The original cannot be verified.']);
                }
                $size += strlen($chunk);
                if ($size > config('tabular.limits.bytes')) {
                    throw ValidationException::withMessages(['admission' => 'The original cannot be verified.']);
                }
                hash_update($hash, $chunk);
            }
            if (! hash_equals($run->input_checksum, hash_final($hash))) {
                throw ValidationException::withMessages(['admission' => 'The original checksum no longer matches.']);
            }
        } finally {
            fclose($stream);
        }
        $existing = ExchangeDataset::query()->where('built_in_pipeline_run_id', $run->id)->first();
        if ($existing !== null) {
            return $existing;
        }
        $settings = $configuration;
        $fields = array_map(fn (array $field): array => [
            'name' => $field['name'], 'type' => $field['type'], 'meaning' => $field['meaning'],
            'required' => (bool) ($field['required'] ?? false), ...array_intersect_key($field, array_flip(['unit', 'precision', 'scale'])),
        ], $settings['columns']);
        foreach ($run->output as $row) {
            if (array_map(strval(...), array_keys($row['data'])) !== array_column($fields, 'name')) {
                throw ValidationException::withMessages(['admission' => 'The candidate schema changed.']);
            }
        }
        $this->guardTabularSeries($run->country_code, $settings['target_series'], $fields);
        ExchangeDatasetEdition::query()->insertOrIgnore([
            'country_code' => $run->country_code, 'dataset_key' => $settings['target_series'],
            'coverage' => $settings['coverage'], 'last_version' => 0,
        ]);
        $edition = ExchangeDatasetEdition::query()->where('country_code', $run->country_code)
            ->where('dataset_key', $settings['target_series'])->where('coverage', $settings['coverage'])->lockForUpdate()->firstOrFail();
        $previous = ExchangeDataset::query()->where('exchange_dataset_edition_id', $edition->id)->latest('id')->first();
        if ($previous !== null && ($previous->metadata['fields'] ?? null) !== $fields) {
            throw ValidationException::withMessages(['admission' => 'The target series contract differs. Choose a new target series.']);
        }
        $edition->increment('last_version');
        $dataset = ExchangeDataset::create([
            'country_code' => $run->country_code, 'built_in_pipeline_run_id' => $run->id,
            'exchange_dataset_edition_id' => $edition->id, 'output_name' => 'table',
            'version_number' => $edition->last_version, 'records' => $run->output,
            'metadata' => [
                'dataset_key' => $settings['target_series'], 'name' => $settings['name'],
                'description' => $settings['description'], 'coverage' => $settings['coverage'], 'fields' => $fields,
                'quality' => ['status' => 'PASSED', 'findings' => []],
                'provenance' => ['run_id' => $run->id, 'workflow' => 'Tabular dataset preparation',
                    'workflow_version' => $run->pipeline_version, 'configuration' => $settings,
                    'configuration_version' => $run->configuration_version, 'runtime' => $run->runtime,
                    'review' => ['reviewer_id' => $reviewer->id, 'review_id' => $review->id],
                    'inputs' => ['input' => ['source' => 'lake', 'version_id' => $input->id, 'checksum' => $run->input_checksum]]],
                'access_conditions' => $conditions, 'availability' => 'EXCHANGE_ONLY',
            ],
        ]);
        $this->dependencies->record($run->country_code, 'warehouse', $input->id, 'exchange', $dataset->id);

        return $dataset;
    }

    /** @param list<string> $headers */
    public function queuePassThrough(User $actor, BuiltInPipelineRun $run, array $headers): ExchangeAdmissionReview
    {
        $this->authorizeCapability($actor, 'execute:tabular-preparation');
        abort_unless($run->pipeline === 'pass-through' && $run->status === 'RUNNING'
            && $run->executed_by_user_id === $actor->id && $run->country_code === $actor->country_code, 403);
        $input = $run->input;
        $this->warehouse->authorizeProcessing($actor, $input);
        $this->warehouse->authorizeResultDisclosure($actor, $input);
        abort_unless($input->source_authorization_grant_id !== null && hash_equals($input->checksum, $run->input_checksum)
            && $headers !== [] && count($headers) === count(array_unique($headers))
            && count($run->output) > 0, 403);
        foreach ($run->output as $record) {
            if (array_keys($record['data'] ?? []) !== $headers) {
                throw ValidationException::withMessages(['admission' => 'The pass-through output differs from the original CSV header.']);
            }
        }
        $conditions = [$this->warehouse->exchangeConditions($actor, $input->id)];

        return ExchangeAdmissionReview::query()->firstOrCreate(
            ['built_in_pipeline_run_id' => $run->id],
            ['country_code' => $actor->country_code, 'output_name' => 'table', 'status' => 'PENDING', 'access_conditions' => $conditions, 'findings' => []],
        );
    }

    private function admitReviewedPassThrough(User $reviewer, ExchangeAdmissionReview $review): ExchangeDataset
    {
        $run = BuiltInPipelineRun::query()->whereKey($review->built_in_pipeline_run_id)->lockForUpdate()->firstOrFail();
        abort_unless($run->pipeline === 'pass-through' && $run->status === 'SUCCEEDED'
            && $run->country_code === $reviewer->country_code, 403);
        $input = $run->input->load('edition.series');
        $this->warehouse->authorizeProcessing($reviewer, $input);
        $this->warehouse->authorizeResultDisclosure($reviewer, $input);
        $conditions = [$this->warehouse->exchangeConditions($reviewer, $input->id)];
        abort_unless($input->source_authorization_grant_id !== null && $conditions === $review->access_conditions, 403);
        $bytes = Storage::disk($input->storageDisk())->get($input->file_path);
        if (! hash_equals($run->input_checksum, hash('sha256', $bytes)) || $run->output === []) {
            throw ValidationException::withMessages(['admission' => 'The pinned pass-through source or output is no longer eligible.']);
        }
        $headers = array_keys($run->output[0]['data'] ?? []);
        if ($headers === [] || count($headers) !== count(array_unique($headers))) {
            throw ValidationException::withMessages(['admission' => 'The pass-through output has no valid headers.']);
        }
        foreach ($run->output as $row) {
            if (array_keys($row['data'] ?? []) !== $headers) {
                throw ValidationException::withMessages(['admission' => 'The pass-through output differs from its original fields.']);
            }
        }
        $existing = ExchangeDataset::query()->where('built_in_pipeline_run_id', $run->id)->first();
        if ($existing !== null) {
            return $existing;
        }
        $key = 'pass-through-'.$input->id;
        $fields = array_map(fn (string $name): array => ['name' => $name, 'type' => 'string', 'meaning' => 'Unchanged source field '.$name, 'required' => false], $headers);
        $this->guardTabularSeries($reviewer->country_code, $key, $fields);
        ExchangeDatasetEdition::query()->insertOrIgnore([
            'country_code' => $reviewer->country_code, 'dataset_key' => $key,
            'coverage' => $input->edition->coverage, 'last_version' => 0,
        ]);
        $edition = ExchangeDatasetEdition::query()->where('country_code', $reviewer->country_code)
            ->where('dataset_key', $key)->where('coverage', $input->edition->coverage)->lockForUpdate()->firstOrFail();
        $edition->increment('last_version');
        $dataset = ExchangeDataset::create([
            'country_code' => $reviewer->country_code, 'built_in_pipeline_run_id' => $run->id,
            'exchange_dataset_edition_id' => $edition->id, 'version_number' => $edition->last_version,
            'output_name' => 'table', 'records' => $run->output,
            'metadata' => [
                'dataset_key' => $key, 'name' => $input->edition->series->name.' (pass-through)',
                'coverage' => $input->edition->coverage, 'fields' => $fields,
                'quality' => ['status' => 'PASSED', 'findings' => []],
                'provenance' => ['workflow' => 'Pass-through (no transformation)', 'run_id' => $run->id,
                    'review' => ['reviewer_id' => $reviewer->id, 'review_id' => $review->id],
                    'input' => ['lake_version_id' => $input->id, 'checksum' => $run->input_checksum]],
                'access_conditions' => $conditions, 'availability' => 'EXCHANGE_ONLY',
            ],
        ]);
        $this->dependencies->record($reviewer->country_code, 'warehouse', $input->id, 'exchange', $dataset->id);

        return $dataset;
    }

    public function queueBuiltIn(User $actor, BuiltInPipelineRun $run): ExchangeAdmissionReview
    {
        $this->authorizeCapability($actor, 'execute:tabular-preparation');
        abort_unless($run->pipeline === 'tabular' && $run->executed_by_user_id === $actor->id, 403);
        $this->tabular->authorizeAdmission($actor, $run);
        $input = $run->input;
        abort_unless($input->source_authorization_grant_id !== null, 403);
        $conditions = [$this->warehouse->exchangeConditions($actor, $input->id)];
        foreach ($this->tabular->referenceVersions($actor, TabularPreparationRevision::findOrFail($run->tabular_preparation_revision_id)) as $reference) {
            if ($reference->id !== $input->id && $reference->source_authorization_grant_id !== null) {
                $conditions[] = $this->warehouse->exchangeConditions($actor, $reference->id);
            }
        }

        return ExchangeAdmissionReview::query()->firstOrCreate(
            ['built_in_pipeline_run_id' => $run->id],
            ['country_code' => $actor->country_code, 'output_name' => 'table', 'status' => 'PENDING', 'access_conditions' => $conditions, 'findings' => []],
        );
    }

    private function admitTabular(User $actor, BuiltInPipelineRun $run, ExchangeAdmissionReview $review): ExchangeDataset
    {

        return DB::transaction(function () use ($actor, $run, $review): ExchangeDataset {
            ApplicationInstance::query()->lockForUpdate()->firstOrFail();
            $run = BuiltInPipelineRun::query()->lockForUpdate()->findOrFail($run->id);
            $this->tabular->authorizeAdmission($actor, $run);
            $input = $run->input->load('edition.series');
            $references = $this->tabular->referenceVersions($actor, TabularPreparationRevision::findOrFail($run->tabular_preparation_revision_id));
            $settings = $run->getAttribute('configuration');
            $key = $settings['target_series'];
            $conditions = $input->source_authorization_grant_id === null ? [] : [$this->warehouse->exchangeConditions($actor, $input->id)];
            foreach ($references as $reference) {
                if ($reference->id !== $input->id && $reference->source_authorization_grant_id !== null) {
                    $conditions[] = $this->warehouse->exchangeConditions($actor, $reference->id);
                }
            }
            abort_unless($review->access_conditions === $conditions, 403);
            $privateOwner = $input->source_authorization_grant_id === null ? $input->collected_by_user_id
                : $references->first(fn (WarehouseDatasetVersion $reference): bool => $reference->source_authorization_grant_id === null)?->collected_by_user_id;
            $existing = ExchangeDataset::query()->where('built_in_pipeline_run_id', $run->id)->first();
            if ($existing !== null) {
                return $existing;
            }
            $fields = array_map(fn (array $field): array => [
                'name' => $field['name'], 'type' => $field['type'] ?? 'string', 'meaning' => $field['meaning'], 'required' => $field['required'],
                ...array_intersect_key($field, array_flip(['unit', 'precision', 'scale'])),
            ], $settings['fields']);
            foreach ($run->output as $row) {
                if (array_keys($row['data']) !== array_column($fields, 'name')) {
                    throw ValidationException::withMessages(['admission' => 'The candidate does not match its ordered contract.']);
                }
                foreach ($fields as $field) {
                    $value = $row['data'][$field['name']];
                    $validType = $field['type'] === 'boolean' ? is_bool($value) : is_string($value);
                    if ((! $validType && $value !== null) || ($field['required'] && ($value === null || $value === ''))) {
                        throw ValidationException::withMessages(['admission' => 'The candidate violates its typed contract.']);
                    }
                }
            }
            $coverage = $settings['coverage'] ?? $input->edition->coverage;
            ExchangeDatasetEdition::query()->insertOrIgnore(['country_code' => $actor->country_code, 'dataset_key' => $key, 'coverage' => $coverage, 'last_version' => 0]);
            $edition = ExchangeDatasetEdition::query()->where('country_code', $actor->country_code)->where('dataset_key', $key)->where('coverage', $coverage)->lockForUpdate()->firstOrFail();
            $seriesEditions = ExchangeDatasetEdition::query()->where('country_code', $actor->country_code)->where('dataset_key', $key)->select('id');
            $previous = ExchangeDataset::query()->whereIn('exchange_dataset_edition_id', $seriesEditions)->latest('id')->first();
            $contract = ['fields' => $fields, 'grain' => $settings['grain'] ?? null];
            $previousContract = $previous === null ? null : ['fields' => $previous->metadata['fields'] ?? null, 'grain' => $previous->metadata['grain'] ?? null];
            if ($previous !== null && $previousContract !== $contract) {
                $baselineHash = hash('sha256', json_encode($previousContract, JSON_THROW_ON_ERROR));
                if (! is_string($settings['compatibility_baseline_hash'] ?? null)
                    || ! hash_equals($baselineHash, $settings['compatibility_baseline_hash'])
                    || trim((string) ($settings['compatibility_reason'] ?? '')) === '') {
                    throw ValidationException::withMessages(['admission' => 'The target has a different field contract. A manager must declare compatibility with an authorized baseline in a new revision or choose a new target series.']);
                }
            }
            $edition->increment('last_version');
            $dataset = ExchangeDataset::create([
                'country_code' => $actor->country_code, 'built_in_pipeline_run_id' => $run->id,
                'exchange_dataset_edition_id' => $edition->id, 'output_name' => 'table', 'version_number' => $edition->last_version,
                'records' => $run->output, 'metadata' => [
                    'dataset_key' => $key, 'name' => $settings['name'], 'description' => $settings['description'], 'coverage' => $coverage, 'fields' => $fields,
                    'grain' => $settings['grain'] ?? null,
                    'quality' => ['status' => 'PASSED', 'findings' => []],
                    'provenance' => ['run_id' => $run->id, 'workflow' => 'Tabular dataset preparation', 'workflow_version' => $run->pipeline_version,
                        'configuration' => $settings, 'configuration_version' => $run->configuration_version,
                        'runtime' => $run->getAttribute('runtime'), 'statistics' => $run->getAttribute('statistics'), 'admitted_by_user_id' => $actor->id,
                        'review' => ['reviewer_id' => $actor->id, 'review_id' => $review->id],
                        'inputs' => ['input' => ['source' => 'lake', 'version_id' => $input->id, 'checksum' => $run->input_checksum]]],
                    'access_conditions' => $conditions,
                    'private_owner_id' => $privateOwner,
                    'availability' => 'EXCHANGE_ONLY',
                ],
            ]);
            $this->dependencies->record($actor->country_code, 'warehouse', $input->id, 'exchange', $dataset->id);
            foreach ($references as $reference) {
                if ($reference->id !== $input->id) {
                    $this->dependencies->record($actor->country_code, 'warehouse', $reference->id, 'exchange', $dataset->id);
                }
            }

            return $dataset;
        });
    }

    public function admit(User $actor, ProcessingRun $run): void
    {
        abort_unless($run->status === 'RUNNING' && $run->country_code === $actor->country_code && $run->executed_by_user_id === $actor->id, 403);
        $contracts = $run->configuration['exchange'] ?? [];
        if ($contracts === []) {
            return;
        }
        $conditions = [];
        foreach ($run->inputs as $input) {
            if (($input['source'] ?? 'warehouse') === 'exchange') {
                $dataset = $this->processingInput($actor, $input['version_id']);
                array_push($conditions, ...$dataset->metadata['access_conditions']);
            } else {
                $conditions[] = $this->warehouse->exchangeConditions($actor, $input['version_id']);
            }
        }
        $conditions = array_values(array_unique($conditions, SORT_REGULAR));
        DB::transaction(function () use ($actor, $run, $contracts, $conditions): void {
            foreach ($contracts as $output => $contract) {
                $rows = $run->results[$output] ?? [];
                $this->validateRows($rows, $contract['fields']);
                $this->validateInheritedFieldMeaning($actor, $run, $output, $contract);
                ExchangeAdmissionReview::create([
                    'country_code' => $run->country_code, 'processing_run_id' => $run->id,
                    'output_name' => $output, 'status' => 'PENDING',
                    'access_conditions' => $conditions, 'findings' => [],
                ]);
                $run->update(['findings' => [...$run->findings, 'admission' => ["{$output} is queued for review before warehouse admission."]]]);
            }
        });
    }

    /** @return Collection<int, ExchangeAdmissionReview> */
    public function reviews(User $actor): Collection
    {
        $this->authorizeCapability($actor, 'approve:review');

        return ExchangeAdmissionReview::query()->with('run', 'builtInRun.input')->where('country_code', $actor->country_code)->latest('id')->get()
            ->filter(fn (ExchangeAdmissionReview $review): bool => $this->canReview($actor, $review))->values();
    }

    /** @return Collection<int, ExchangeAdmissionReview> */
    public function runReviews(User $actor, ProcessingRun $run): Collection
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code') && $run->country_code === $actor->country_code && $run->executed_by_user_id === $actor->id, 403);

        return ExchangeAdmissionReview::query()->whereBelongsTo($run, 'run')->latest('id')->get();
    }

    public function review(User $actor, ExchangeAdmissionReview $review): ExchangeAdmissionReview
    {
        $this->authorizeCapability($actor, 'approve:review');
        abort_unless($this->canReview($actor, $review), 403);

        return $review->load('run', 'builtInRun.input');
    }

    public function inspectReview(User $actor, ExchangeAdmissionReview $review): ExchangeAdmissionReview
    {
        if ($review->built_in_pipeline_run_id !== null && $review->builtInRun?->executed_by_user_id === $actor->id) {
            abort_unless($review->country_code === $actor->country_code, 403);
            match ($review->builtInRun->pipeline) {
                'standardize' => $this->standardization->view($actor, $review->builtInRun),
                'tabular' => $this->tabular->view($actor, $review->builtInRun),
                'pass-through' => app(PassThroughService::class)->view($actor, $review->builtInRun),
                default => abort(403),
            };

            return $review->load('builtInRun.input');
        }

        return $this->review($actor, $review);
    }

    public function canDecideReview(User $actor, ExchangeAdmissionReview $review): bool
    {
        return $actor->hasPermissionTo('approve:review') && $this->canReview($actor, $review);
    }

    public function decide(User $actor, ExchangeAdmissionReview $review, string $decision, string $finding, ?string $correction = null): ExchangeAdmissionReview
    {
        $this->review($actor, $review);
        $data = Validator::make(['decision' => $decision, 'finding' => $finding, 'correction' => $correction], [
            'decision' => ['required', 'in:APPROVED,REJECTED'],
            'finding' => ['required_if:decision,REJECTED', 'nullable', 'string', 'min:10', 'max:2000'],
            'correction' => ['required_if:decision,REJECTED', 'nullable', 'string', 'min:10', 'max:2000'],
        ])->validate();

        return DB::transaction(function () use ($actor, $review, $data): ExchangeAdmissionReview {
            $review = ExchangeAdmissionReview::query()->lockForUpdate()->findOrFail($review->id);
            abort_unless($review->status === 'PENDING' && ($review->run?->status === 'SUCCEEDED' || $review->builtInRun?->status === 'SUCCEEDED') && $this->canReview($actor, $review), 403);
            if ($review->built_in_pipeline_run_id !== null) {
                if ($data['decision'] === 'APPROVED') {
                    match ($review->builtInRun->pipeline) {
                        'standardize' => $this->admitStandardized($actor, $review),
                        'tabular' => $this->admitTabular($actor, $review->builtInRun, $review),
                        'pass-through' => $this->admitReviewedPassThrough($actor, $review),
                        default => abort(403),
                    };
                }
                $review->update(['status' => $data['decision'], 'findings' => $data['decision'] === 'REJECTED' ? [$data['finding'], $data['correction']] : (filled($data['finding'] ?? null) ? [$data['finding']] : []),
                    'reviewed_by_user_id' => $actor->id, 'decided_at' => now()]);

                return $review;
            }
            $contract = $review->run->configuration['exchange'][$review->output_name];
            $rows = $review->run->results[$review->output_name] ?? [];
            $this->validateRows($rows, $contract['fields']);
            $this->validateInheritedFieldMeaning($actor, $review->run, $review->output_name, $contract);
            if ($data['decision'] === 'APPROVED') {
                $this->createVersion($review->run, $review->output_name, $rows,
                    $this->metadata($review->run, $contract, $review->access_conditions,
                        ['reviewer_id' => $actor->id, 'finding' => $data['finding'] ?? null, 'review_id' => $review->id]));
            }
            $review->update(['status' => $data['decision'], 'findings' => $data['decision'] === 'REJECTED' ? [$data['finding'], $data['correction']] : (filled($data['finding'] ?? null) ? [$data['finding']] : []),
                'reviewed_by_user_id' => $actor->id, 'decided_at' => now()]);

            return $review;
        });
    }

    /** @param array<string, mixed> $contract @param array<int, array<string, mixed>> $conditions @param array<string, mixed>|null $decision */
    private function metadata(ProcessingRun $run, array $contract, array $conditions, ?array $decision = null): array
    {
        if (isset($contract['handoff'])) {
            $input = $run->inputs['source'] ?? null;
            $version = isset($input['version_id']) ? WarehouseDatasetVersion::query()->findOrFail($input['version_id']) : null;
            if (($contract['handoff']['kind'] ?? null) !== 'hapt'
                || count($run->inputs) !== 1 || $version === null
                || $version->edition->series->data_source_id !== $contract['handoff']['source_id']
                || array_column($contract['fields'], 'name') !== ['amount', 'currency', 'budget_line']) {
                throw ValidationException::withMessages(['admission' => 'The HAPT handoff does not match its pinned lake source and expenditure contract.']);
            }
        }

        return [
            ...(! isset($contract['handoff']) ? [] : ['handoff' => $contract['handoff']]),
            'dataset_key' => $this->datasetKey($contract), 'name' => $contract['name'], 'coverage' => $contract['coverage'], 'fields' => $contract['fields'],
            'quality' => ['status' => ($run->findings['check_warnings'] ?? []) === [] ? 'PASSED' : 'WARNING',
                'findings' => $run->findings['check_warnings'] ?? [], 'checks' => $run->findings['checks'] ?? []],
            'provenance' => ['run_id' => $run->id, 'workflow' => $run->configuration['name'], 'workflow_version' => $run->configuration['version'], 'inputs' => $run->inputs, 'processor_versions' => $run->processor_versions,
                'mappings' => array_values(array_map(fn (array $step): array => $step['mapping'], array_filter($run->configuration['steps'], fn (array $step): bool => $step['type'] === 'map'))),
                ...($decision === null ? [] : ['review' => $decision])],
            'access_conditions' => $conditions, 'availability' => 'EXCHANGE_ONLY',
        ];
    }

    /** @param array<int, array<string, mixed>> $rows @param array<string, mixed> $metadata */
    private function createVersion(ProcessingRun $run, string $output, array $rows, array $metadata): ExchangeDataset
    {
        ApplicationInstance::query()->lockForUpdate()->firstOrFail();
        $this->guardTabularSeries($run->country_code, $metadata['dataset_key'], $metadata['fields']);
        ExchangeDatasetEdition::query()->insertOrIgnore([
            'country_code' => $run->country_code, 'dataset_key' => $metadata['dataset_key'],
            'coverage' => $metadata['coverage'], 'last_version' => 0,
        ]);
        $edition = ExchangeDatasetEdition::query()->where('country_code', $run->country_code)
            ->where('dataset_key', $metadata['dataset_key'])->where('coverage', $metadata['coverage'])
            ->lockForUpdate()->firstOrFail();
        $edition->increment('last_version');
        $version = ExchangeDataset::create([
            'country_code' => $run->country_code, 'processing_run_id' => $run->id, 'exchange_dataset_edition_id' => $edition->id,
            'output_name' => $output, 'version_number' => $edition->last_version, 'records' => $rows, 'metadata' => $metadata,
        ]);
        $this->dependencies->record($run->country_code, 'processing_run', $run->id, 'exchange', $version->id);

        return $version;
    }

    /** @param array<int, array<string, mixed>> $fields */
    private function guardTabularSeries(string $country, string $key, array $fields): void
    {
        $editions = ExchangeDatasetEdition::query()->where('country_code', $country)->where('dataset_key', $key)->select('id');
        $versions = ExchangeDataset::query()->where('country_code', $country)->whereIn('exchange_dataset_edition_id', $editions);
        $tabularRuns = BuiltInPipelineRun::query()->where('pipeline', 'tabular')->select('id');
        if (! (clone $versions)->whereIn('built_in_pipeline_run_id', $tabularRuns)->exists()) {
            return;
        }
        $latest = $versions->latest('id')->first();
        if ($latest !== null && (($latest->metadata['fields'] ?? null) !== $fields || ($latest->metadata['grain'] ?? null) !== null)) {
            throw ValidationException::withMessages(['admission' => 'The target series has a different tabular contract. Choose another target series or resolve compatibility through a preparation revision.']);
        }
    }

    /** @return array{updated_inputs: bool, newer_versions: array<int, array{source: string, version_id: int}>} */
    public function impact(User $actor, ExchangeDataset $dataset): array
    {
        $this->detail($actor, $dataset);
        $newer = [];
        $ancestors = collect($this->dependencies->ancestors($dataset->country_code, 'exchange', $dataset->id))->groupBy('kind');
        $warehouseVersions = WarehouseDatasetVersion::query()->whereIn('id', $ancestors->get('warehouse', collect())->pluck('id'))->get();
        $warehouseEditions = $warehouseVersions->groupBy('warehouse_dataset_edition_id')->map(fn ($versions): int => $versions->max('version_number'));
        if ($warehouseEditions->isNotEmpty()) {
            foreach (WarehouseDatasetVersion::query()->whereIn('warehouse_dataset_edition_id', $warehouseEditions->keys())
                ->where('country_code', $actor->country_code)->lazyByIdDesc(200) as $candidate) {
                if ($candidate->version_number <= $warehouseEditions->get($candidate->warehouse_dataset_edition_id)) {
                    continue;
                }
                try {
                    $this->warehouse->view($actor, $candidate);
                    if ($candidate->getAttribute('audit_redacted') === true) {
                        continue;
                    }
                } catch (AuthorizationException|HttpException) {
                    continue;
                }
                $newer['warehouse:'.$candidate->id] = ['source' => 'warehouse', 'version_id' => $candidate->id];
                if (count($newer) >= 25) {
                    break;
                }
            }
        }
        $exchangeVersions = ExchangeDataset::query()->select(['id', 'exchange_dataset_edition_id', 'version_number'])
            ->whereIn('id', $ancestors->get('exchange', collect())->pluck('id'))->get();
        $exchangeEditions = $exchangeVersions->whereNotNull('exchange_dataset_edition_id')->groupBy('exchange_dataset_edition_id')
            ->map(fn ($versions): int => $versions->max('version_number'));
        if ($exchangeEditions->isNotEmpty()) {
            $conditionAccess = [];
            foreach (ExchangeDataset::query()->select(['id', 'country_code', 'exchange_dataset_edition_id', 'version_number', 'metadata'])
                ->whereIn('exchange_dataset_edition_id', $exchangeEditions->keys())->where('country_code', $actor->country_code)->lazyByIdDesc(200) as $candidate) {
                if (count($newer) >= 25) {
                    break;
                }
                $key = hash('sha256', json_encode([$candidate->metadata['access_conditions'] ?? [], $candidate->metadata['private_owner_id'] ?? null], JSON_THROW_ON_ERROR));
                $conditionAccess[$key] ??= $this->canAccess($actor, $candidate);
                if ($candidate->version_number > $exchangeEditions->get($candidate->exchange_dataset_edition_id) && $conditionAccess[$key]) {
                    $newer['exchange:'.$candidate->id] = ['source' => 'exchange', 'version_id' => $candidate->id];
                }
            }
        }

        return ['updated_inputs' => $newer !== [], 'newer_versions' => array_values($newer)];
    }

    public function current(User $actor, ExchangeDataset $dataset): ?ExchangeDataset
    {
        $this->detail($actor, $dataset);

        return ExchangeDataset::query()->where('country_code', $dataset->country_code)->where('is_current', true)
            ->where('exchange_dataset_edition_id', $dataset->exchange_dataset_edition_id)->get()
            ->first(fn (ExchangeDataset $candidate): bool => $this->canAccess($actor, $candidate));
    }

    public function selectCurrent(User $actor, ExchangeDataset $dataset): void
    {
        $this->authorizeCapability($actor, 'manage:ingestion-pipelines');
        $this->detail($actor, $dataset);
        if ($dataset->exchange_dataset_edition_id === null) {
            throw ValidationException::withMessages(['version' => 'Only admitted versions with a dataset edition can be selected as current.']);
        }
        DB::transaction(function () use ($dataset): void {
            ExchangeDatasetEdition::query()->whereKey($dataset->exchange_dataset_edition_id)->lockForUpdate()->firstOrFail();
            ExchangeDataset::query()->where('exchange_dataset_edition_id', $dataset->exchange_dataset_edition_id)
                ->where('is_current', true)->update(['is_current' => false]);
            ExchangeDataset::query()->whereKey($dataset->id)->update(['is_current' => true]);
        });
    }

    /** @param array<string, mixed> $contract */
    private function datasetKey(array $contract): string
    {
        if (isset($contract['dataset_key'])) {
            return $contract['dataset_key'];
        }

        $legacyName = Str::slug($contract['name']);

        return $legacyName !== '' ? $legacyName : 'legacy-'.substr(hash('sha256', $contract['name']), 0, 16);
    }

    private function canReview(User $actor, ExchangeAdmissionReview $review): bool
    {
        if ($review->country_code !== $actor->country_code
            || ($review->builtInRun ?? $review->run)?->executed_by_user_id === $actor->id) {
            return false;
        }

        if ($review->built_in_pipeline_run_id !== null) {
            try {
                $this->standardization->authorizeInput($actor, $review->builtInRun->input);
            } catch (AuthorizationException|HttpException|ValidationException) {
                return false;
            }
            if ($review->builtInRun->input->source_authorization_grant_id === null) {
                return false;
            }
        }

        return $this->canUseConditions($actor, $review->access_conditions);
    }

    /** @param array<int, array<string, mixed>> $conditions */
    private function canUseConditions(User $actor, array $conditions, bool $export = false): bool
    {
        foreach ($conditions as $condition) {
            try {
                $this->warehouse->authorizeExchangeAccess($actor, $condition, $export);
            } catch (AuthorizationException|HttpException|ValidationException) {
                return false;
            }
        }

        return true;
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
    public function preview(User $actor, ExchangeDataset $dataset, int $page = 1): array
    {
        return array_slice($this->detail($actor, $dataset)->records, (max(1, $page) - 1) * 25, 25);
    }

    public function processingInput(User $actor, int $id): ExchangeDataset
    {
        $dataset = ExchangeDataset::query()->findOrFail($id);
        $this->detail($actor, $dataset);
        if ($dataset->built_in_pipeline_run_id !== null) {
            throw ValidationException::withMessages(['inputs' => 'Prepared warehouse datasets cannot be used as processing inputs. Select a Data lake version instead.']);
        }
        foreach ($dataset->metadata['access_conditions'] as $condition) {
            $this->warehouse->authorizeExchangeAccess($actor, $condition);
            $this->warehouse->authorizeExchangeTransformation($actor, $condition);
        }

        return $dataset;
    }

    public function inspectProcessingInput(User $actor, int $id): ExchangeDataset
    {
        return $this->detail($actor, ExchangeDataset::findOrFail($id));
    }

    public function ensureStableEditionContract(User $actor, ExchangeDataset $dataset): void
    {
        $this->processingInput($actor, $dataset->id);
        if ($dataset->exchange_dataset_edition_id === null || $dataset->version_number === null) {
            return;
        }
        foreach (ExchangeDataset::query()->select(['id', 'metadata'])->where('exchange_dataset_edition_id', $dataset->exchange_dataset_edition_id)
            ->where('version_number', '<', $dataset->version_number)->lazyById(200) as $previous) {
            if (($previous->metadata['fields'] ?? []) !== ($dataset->metadata['fields'] ?? [])) {
                throw ValidationException::withMessages(['inputs' => 'Exchange field structure, meaning, units or currency changed within this edition. Ask a manager to bind this version in a new workflow before rerunning.']);
            }
        }
    }

    public function relate(User $actor, ExchangeDataset $left, string $leftField, ExchangeDataset $right, string $rightField, string $description): ExchangeDatasetRelationship
    {
        $this->authorizeCapability($actor, 'manage:ingestion-pipelines');
        $this->detail($actor, $left);
        $this->detail($actor, $right);
        $data = Validator::make(compact('leftField', 'rightField', 'description'), [
            'leftField' => ['required', 'string', 'max:100'],
            'rightField' => ['required', 'string', 'max:100'],
            'description' => ['required', 'string', 'max:2000'],
        ])->validate();
        foreach ([[$left, $data['leftField']], [$right, $data['rightField']]] as [$dataset, $field]) {
            if (! in_array($field, array_column($dataset->metadata['fields'], 'name'), true)) {
                throw ValidationException::withMessages(['fields' => 'Both relationship fields must exist in their exact dataset versions.']);
            }
        }

        return ExchangeDatasetRelationship::create([
            'country_code' => $actor->country_code, 'left_dataset_id' => $left->id, 'left_field' => $leftField,
            'right_dataset_id' => $right->id, 'right_field' => $rightField, 'description' => $description, 'created_by_user_id' => $actor->id,
        ]);
    }

    /** @return Collection<int, ExchangeDatasetRelationship> */
    public function relationships(User $actor, ExchangeDataset $dataset): Collection
    {
        $this->detail($actor, $dataset);

        return ExchangeDatasetRelationship::query()->with('leftDataset', 'rightDataset')->where('country_code', $actor->country_code)
            ->where(fn ($query) => $query->where('left_dataset_id', $dataset->id)->orWhere('right_dataset_id', $dataset->id))
            ->latest('id')->get()->filter(function (ExchangeDatasetRelationship $relationship) use ($actor): bool {
                try {
                    $this->detail($actor, $relationship->leftDataset);
                    $this->detail($actor, $relationship->rightDataset);

                    return true;
                } catch (AuthorizationException|HttpException) {
                    return false;
                }
            })->values();
    }

    /** @param array<int, array<string, mixed>> $requirements */
    public function validateProcessingRequirements(User $actor, ExchangeDataset $dataset, array $requirements): void
    {
        $this->processingInput($actor, $dataset->id);
        foreach ($requirements as $required) {
            $field = collect($dataset->metadata['fields'])->firstWhere('name', $required['name']);
            foreach (['type', 'meaning', 'unit', 'currency'] as $attribute) {
                if ($field === null || (array_key_exists($attribute, $required) && ($field[$attribute] ?? null) !== $required[$attribute])) {
                    throw ValidationException::withMessages(['inputs' => 'Exchange version #'.$dataset->id.' has an incompatible '.$required['name'].' '.$attribute.'. Select a compatible version or update the workflow.']);
                }
            }
        }
    }

    public function validateJoinKeyMeaning(User $actor, int $id, string $fieldName, string $meaning): void
    {
        $dataset = $this->processingInput($actor, $id);
        $field = collect($dataset->metadata['fields'])->firstWhere('name', $fieldName);
        if ($field === null || ($field['meaning'] ?? null) !== $meaning) {
            throw ValidationException::withMessages(['inputs' => 'Exchange version #'.$id.' join field '.$fieldName.' has a different meaning from the manager-declared key. Choose compatible inputs or reconfigure the mapping.']);
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function processingRecords(User $actor, int $id, string $checksum): array
    {
        $dataset = $this->processingInput($actor, $id);
        if (hash('sha256', json_encode($dataset->records, JSON_THROW_ON_ERROR)) !== $checksum) {
            throw ValidationException::withMessages(['inputs' => 'Exchange version checksum changed. Start a new run with a verified version.']);
        }

        return array_map(fn (array $row, int $index): array => ['data' => $row['data'],
            'lineage' => [['exchange_version_id' => $dataset->id, 'row' => $index + 1, 'upstream' => $row['lineage']]]], $dataset->records, array_keys($dataset->records));
    }

    public function export(User $actor, ExchangeDataset $dataset): StreamedResponse
    {
        abort_unless($this->canExport($actor, $dataset), 403);

        return response()->streamDownload(function () use ($dataset): void {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, array_column($dataset->metadata['fields'], 'name'));
            foreach ($dataset->records as $row) {
                fputcsv($stream, array_map(function (array $field) use ($row): string {
                    $value = $row['data'][$field['name']];

                    return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
                }, $dataset->metadata['fields']));
            }
            fclose($stream);
        }, 'warehouse-dataset-'.$dataset->id.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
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

    /** @param array<string, mixed> $contract */
    private function validateInheritedFieldMeaning(User $actor, ProcessingRun $run, string $output, array $contract): void
    {
        $fieldsByNode = [];
        foreach ($run->inputs as $name => $input) {
            if (($input['source'] ?? 'warehouse') === 'warehouse') {
                $version = $this->warehouse->processingVersion($actor, $input['version_id']);
                $manifest = $version->getAttribute('pipeline_manifest');
                $fields = is_array($manifest) ? ($manifest['field_descriptions'] ?? []) : [];
                $fieldsByNode[$name] = $version->version_number > 1
                    ? array_map(fn (array $field): array => [...$field, 'unit' => $field['unit'] ?? null, 'currency' => $field['currency'] ?? null], $fields)
                    : $fields;
            } else {
                $fieldsByNode[$name] = $this->processingInput($actor, $input['version_id'])->metadata['fields'] ?? [];
            }
        }
        foreach ($run->configuration['steps'] as $step) {
            $fieldsByNode[$step['output']] = $this->fieldSemantics->advance($fieldsByNode, $step);
        }
        foreach ($fieldsByNode[$output] ?? [] as $field) {
            $outputField = collect($contract['fields'])->firstWhere('name', $field['name']);
            if ($outputField === null) {
                continue;
            }
            foreach (['meaning', 'unit', 'currency'] as $attribute) {
                if (array_key_exists($attribute, $field) && ($outputField[$attribute] ?? null) !== $field[$attribute]) {
                    throw ValidationException::withMessages(['admission' => $field['name'].' '.$attribute.' no longer matches the pinned input. Ask a manager to resolve the output contract or mapping before rerunning.']);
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

        if (isset($dataset->metadata['private_owner_id']) && $dataset->metadata['private_owner_id'] !== $actor->id) {
            return false;
        }

        return $this->canUseConditions($actor, $dataset->metadata['access_conditions'], $export);
    }
}
