<?php

namespace App\Services\Warehouse;

use App\Enums\CollectionRunStatus;
use App\Enums\CurrencyBasis;
use App\Enums\GeographyLevel;
use App\Enums\SourceIngestionPipelineStatus;
use App\Enums\SourcePeriodType;
use App\Models\CollectionRun;
use App\Models\DataSource;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceIngestionPipeline;
use App\Models\SourceSubmission;
use App\Models\StagedSource;
use App\Models\User;
use App\Services\SourceAuthorizationGrantService;
use App\Services\SourceIngestionPipelines\IngestionPipelineContext;
use App\Services\SourceIngestionPipelines\SourceIngestionAdapterRegistry;
use App\Services\SourceIngestionPipelines\SourceIngestionPipelineRunner;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class SourceIngestionPipelineService
{
    public function __construct(
        private readonly SourceIngestionAdapterRegistry $registry,
        private readonly SourceIngestionPipelineRunner $runner,
        private readonly SourceAuthorizationGrantService $grantService,
        private readonly SourceSubmissionService $submissionService,
    ) {}

    /** @return array<string, array<string, mixed>> */
    public function descriptors(): array
    {
        return $this->registry->descriptors();
    }

    /** @return array<int, array<string, mixed>> */
    public function configurationSchema(string $adapterKey): array
    {
        return $this->registry->configurationSchema($adapterKey);
    }

    /** @return array<string, mixed> */
    public function defaultConfiguration(string $adapterKey): array
    {
        return $this->registry->defaultConfiguration($adapterKey);
    }

    /** @param array<string, mixed> $configuration @return array<string, mixed> */
    public function validateConfiguration(string $adapterKey, array $configuration): array
    {
        return $this->registry->validateConfiguration($adapterKey, $configuration);
    }

    public function nextVersionForDataSource(int $dataSourceId): string
    {
        $highestVersion = SourceIngestionPipeline::query()
            ->where('data_source_id', $dataSourceId)
            ->pluck('version')
            ->map(function (mixed $version): int {
                $version = (string) $version;

                if (preg_match('/^v(\d+)$/', $version, $matches) === 1) {
                    return (int) $matches[1];
                }

                return preg_match('/^(\d+)\.\d+\.\d+$/', $version, $matches) === 1 ? (int) $matches[1] : 0;
            })
            ->max();

        return 'v'.($highestVersion + 1);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $administrator, array $attributes): SourceIngestionPipeline
    {
        Gate::forUser($administrator)->authorize('create', SourceIngestionPipeline::class);
        $validated = $this->validateAttributes($attributes);
        if (collect($validated['steps'])->contains(fn (array $step): bool => ! in_array($step['adapter_key'], ['file_upload', 'api_pull', 'sftp_pickup'], true))) {
            throw ValidationException::withMessages(['steps' => 'Parsing and aggregation belong in Data Processing. Collection pipelines only acquire and preserve source data.']);
        }
        if (! in_array($validated['steps'][0]['adapter_key'] ?? null, ['file_upload', 'api_pull', 'sftp_pickup'], true)) {
            throw ValidationException::withMessages(['steps' => 'Choose an acquisition adapter as the first pipeline step.']);
        }
        $validated['steps'] = collect($validated['steps'])->map(function (array $step): array {
            $step['configuration'] = $this->registry->validateConfiguration($step['adapter_key'], $step['configuration'] ?? []);

            return $step;
        })->all();
        $this->registry->validateExecutableSequence($validated['steps'], ! $this->startsWithAcquisition($validated['steps']));
        $dataSource = DataSource::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($validated['data_source_id']);

        return DB::transaction(function () use ($administrator, $dataSource, $validated): SourceIngestionPipeline {
            $pipeline = SourceIngestionPipeline::create([
                'pipeline_id' => (string) Str::uuid(),
                'data_source_id' => $dataSource->getKey(),
                'country_code' => $dataSource->country_code,
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'version' => $validated['version'],
                'status' => SourceIngestionPipelineStatus::Draft,
                'created_by_user_id' => $administrator->id,
            ]);
            $pipeline->steps()->createMany($this->stepAttributes($validated['steps']));

            return $pipeline->load('steps', 'dataSource');
        });
    }

    public function activate(User $administrator, SourceIngestionPipeline $pipeline): SourceIngestionPipeline
    {
        Gate::forUser($administrator)->authorize('update', $pipeline);
        $pipeline->loadMissing('steps');
        if (SourceIngestionPipelineStatus::from((string) $pipeline->getRawOriginal('status')) !== SourceIngestionPipelineStatus::Draft) {
            throw ValidationException::withMessages(['pipeline' => 'Only draft pipelines can be activated.']);
        }
        $this->registry->validateExecutableSequence($pipeline->steps, ! $this->startsWithAcquisition($pipeline->steps));
        foreach ($pipeline->steps as $step) {
            $configuration = $step->getAttribute('configuration');
            $targetLevel = is_array($configuration) ? ($configuration['target_level'] ?? '') : '';
            if ($step->adapter_key === 'aggregation' && ! GeographyLevel::tryFrom((string) $targetLevel)) {
                throw ValidationException::withMessages(['pipeline' => 'Aggregation steps require a valid target geography level.']);
            }
        }

        return DB::transaction(function () use ($administrator, $pipeline): SourceIngestionPipeline {
            SourceIngestionPipeline::query()
                ->where('data_source_id', $pipeline->data_source_id)
                ->where('name', $pipeline->name)
                ->where('status', SourceIngestionPipelineStatus::Active->value)
                ->update([
                    'status' => SourceIngestionPipelineStatus::Retired->value,
                    'retired_at' => now(),
                    'retirement_reason' => 'Superseded by pipeline version '.$pipeline->version.'.',
                ]);
            $pipeline->update([
                'status' => SourceIngestionPipelineStatus::Active,
                'activated_by_user_id' => $administrator->id,
                'activated_at' => now(),
            ]);

            return $pipeline->refresh();
        });
    }

    public function retire(User $administrator, SourceIngestionPipeline $pipeline, string $reason): SourceIngestionPipeline
    {
        Gate::forUser($administrator)->authorize('update', $pipeline);
        if (SourceIngestionPipelineStatus::from((string) $pipeline->getRawOriginal('status')) !== SourceIngestionPipelineStatus::Active) {
            throw ValidationException::withMessages(['pipeline' => 'Only active pipelines can be retired.']);
        }

        $pipeline->update([
            'status' => SourceIngestionPipelineStatus::Retired,
            'retired_at' => now(),
            'retirement_reason' => $reason,
        ]);

        return $pipeline->refresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function run(User $operator, SourceIngestionPipeline $pipeline, array $attributes): SourceSubmission
    {
        Gate::forUser($operator)->authorize('create', SourceSubmission::class);

        if (SourceIngestionPipelineStatus::from((string) $pipeline->getRawOriginal('status')) !== SourceIngestionPipelineStatus::Active) {
            throw ValidationException::withMessages(['pipeline' => 'Only active pipelines can be run.']);
        }

        $pipeline->loadMissing('steps', 'dataSource');
        $firstStep = $pipeline->steps->first();
        if ($firstStep === null || ! in_array($firstStep->adapter_key, ['api_pull', 'sftp_pickup'], true)) {
            throw ValidationException::withMessages(['pipeline' => 'Run now is available only for acquisition-first pipelines.']);
        }

        $grant = SourceAuthorizationGrant::query()
            ->whereKey($attributes['grant_id'] ?? null)
            ->where('data_source_id', $pipeline->data_source_id)
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'ACTIVE')
            ->get()
            ->first(fn (SourceAuthorizationGrant $candidate): bool => in_array('staging', $candidate->operations ?? [], true));

        if ($grant === null) {
            throw ValidationException::withMessages(['pipeline' => 'An active staging grant is required before the pipeline can run.']);
        }

        $metadata = Validator::make($attributes, [
            'concepts' => ['required', 'array', 'min:1'],
            'concepts.*' => ['required', 'string', 'max:255'],
            'period' => ['required', 'string', 'max:50'],
            'period_type' => ['required', Rule::enum(SourcePeriodType::class)],
            'geography' => ['required', 'string', 'max:100'],
            'vintage' => ['required', 'string', 'max:100'],
            'extracted_at' => ['required', 'date'],
            'provenance_uri' => ['required', 'url', 'max:2048'],
        ])->validate();

        $concepts = $metadata['concepts'];
        $period = $metadata['period'];
        $geography = $metadata['geography'];
        foreach ($concepts as $concept) {
            $this->grantService->authorizeForStaging($operator, [
                'grant_id' => $grant->id,
                'concept' => $concept,
                'period' => $period,
                'geography' => $geography,
            ]);
        }
        $dataSource = $pipeline->dataSource;
        if ($dataSource === null) {
            throw ValidationException::withMessages(['pipeline' => 'The pipeline must belong to a source system before it can be run.']);
        }
        $run = CollectionRun::create([
            'country_code' => $pipeline->country_code,
            'data_source_id' => $dataSource->id,
            'source_ingestion_pipeline_id' => $pipeline->id,
            'source_authorization_grant_id' => $grant->id,
            'attempted_by_user_id' => $operator->id,
            'channel' => 'submission',
            'status' => CollectionRunStatus::Running,
            'scope' => ['concepts' => $concepts, 'period' => $period, 'geography' => $geography, 'vintage' => $metadata['vintage']],
            'started_at' => now(),
        ]);

        $acquisitionContext = new IngestionPipelineContext(
            actor: $operator,
            payload: '',
            metadata: [
                'format' => data_get($firstStep->getAttribute('configuration'), 'format', 'JSON'),
                'concepts' => $concepts,
                'units' => (string) (config('health_financing.source_submission.units')[0] ?? 'ETB'),
                'period' => $period,
                'geography' => $geography,
            ],
        );
        try {
            $context = $this->runner->collect($pipeline, $acquisitionContext);
            $checksum = hash('sha256', $context->payload);
            $run->update(['checksum' => $checksum]);

            return DB::transaction(function () use ($operator, $pipeline, $grant, $dataSource, $metadata, $attributes, $concepts, $period, $geography, $context, $checksum, $run): SourceSubmission {
                DataSource::query()->whereKey($dataSource->id)->lockForUpdate()->firstOrFail();
                foreach ($concepts as $concept) {
                    $this->grantService->authorizeForStaging($operator, [
                        'grant_id' => $grant->id, 'concept' => $concept,
                        'period' => $period, 'geography' => $geography,
                    ]);
                }
                $latest = SourceSubmission::query()
                    ->where('data_source_id', $dataSource->id)
                    ->where('source_authorization_grant_id', $grant->id)
                    ->where('provenance_uri', $metadata['provenance_uri'])
                    ->where('period', $period)
                    ->where('geography', $geography)
                    ->where('vintage', $metadata['vintage'])
                    ->latest('id')
                    ->first();

                if ($latest !== null && $latest->getRawOriginal('status') === 'STAGED'
                    && $latest->checksum === $checksum
                    && $latest->period_type === $metadata['period_type']
                    && count(array_diff($concepts, $latest->concepts ?? [])) === 0
                    && count(array_diff($latest->concepts ?? [], $concepts)) === 0
                    && StagedSource::query()->where('source_submission_id', $latest->id)
                        ->where('source_ingestion_pipeline_id', $pipeline->id)->exists()) {
                    $run->update([
                        'status' => CollectionRunStatus::Unchanged,
                        'source_submission_id' => $latest->id,
                        'completed_at' => now(),
                    ]);

                    return $latest;
                }

                $sourceOwner = $grant->sourceOwner;
                $submission = $this->submissionService->create($operator, [
                    'country_code' => $pipeline->country_code,
                    'grant_id' => $grant->id,
                    'publisher' => data_get($sourceOwner, 'name') ?? data_get($dataSource->provider, 'name'),
                    'source_name' => $dataSource->name,
                    'source_system' => $dataSource->code,
                    'concepts' => $concepts,
                    'period' => $period,
                    'period_type' => $metadata['period_type'],
                    'geography' => $geography,
                    'format' => $context->metadata['format'] ?? 'JSON',
                    'units' => $context->metadata['units'] ?? (config('health_financing.source_submission.units')[0] ?? 'ETB'),
                    'currency_basis' => $attributes['currency_basis'] ?? CurrencyBasis::NotApplicable->value,
                    'vintage' => $metadata['vintage'],
                    'extracted_at' => $metadata['extracted_at'],
                    'contact' => $dataSource->contact ?? data_get($sourceOwner, 'contact'),
                    'provenance_uri' => $metadata['provenance_uri'],
                    'payload' => $context->payload,
                ], preparedContext: $context);
                $run->update([
                    'status' => $submission->getRawOriginal('status') === 'STAGED' ? CollectionRunStatus::Collected : CollectionRunStatus::Quarantined,
                    'source_submission_id' => $submission->id,
                    'completed_at' => now(),
                ]);

                return $submission;
            });
        } catch (Throwable $exception) {
            $run->refresh();
            $acquired = array_key_exists('acquisition', $acquisitionContext->manifest);
            $failedBeforePreservation = $run->checksum === null;
            $run->update([
                'status' => CollectionRunStatus::Failed,
                'checksum' => $acquired && $failedBeforePreservation ? hash('sha256', $acquisitionContext->payload) : $run->checksum,
                'failure_code' => $exception instanceof ValidationException
                    ? ($failedBeforePreservation ? ($acquired ? 'PAYLOAD_INVALID' : 'ACQUISITION_FAILED') : 'VALIDATION_FAILED')
                    : 'COLLECTION_FAILED',
                'completed_at' => now(),
            ]);

            throw $exception;
        }
    }

    /** @return array<string, mixed> */
    private function validateAttributes(array $attributes): array
    {
        return Validator::make($attributes, [
            'data_source_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'version' => ['required', 'string', 'max:50', 'regex:/^v\\d+$/'],
            'steps' => ['required', 'array', 'min:1'],
            'steps.*.adapter_key' => ['required', 'string', Rule::in(array_keys($this->registry->descriptors()))],
            'steps.*.adapter_version' => ['required', 'string', 'max:50'],
            'steps.*.configuration' => ['nullable', 'array'],
        ])->validate();
    }

    /** @param array<int, array<string, mixed>> $steps */
    private function stepAttributes(array $steps): array
    {
        return collect($steps)->values()->map(fn (array $step, int $position): array => [
            'position' => $position + 1,
            'adapter_key' => $step['adapter_key'],
            'adapter_version' => $step['adapter_version'],
            'configuration' => $step['configuration'] ?? [],
        ])->all();
    }

    /** @param array<int, array<string, mixed>>|Collection<int, mixed> $steps */
    private function startsWithAcquisition(iterable $steps): bool
    {
        $first = collect($steps)->first();

        if (is_array($first)) {
            return in_array($first['adapter_key'] ?? null, ['api_pull', 'sftp_pickup'], true);
        }

        return in_array($first?->adapter_key, ['api_pull', 'sftp_pickup'], true);
    }
}
