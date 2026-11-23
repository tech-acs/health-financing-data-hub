<?php

namespace App\Services\Warehouse;

use App\Enums\SourceIngestionPipelineStatus;
use App\Models\DataSource;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceIngestionPipeline;
use App\Models\SourceOwner;
use App\Models\SourceSubmission;
use App\Models\User;
use App\Models\WarehouseDatasetEdition;
use App\Models\WarehouseDatasetSeries;
use App\Models\WarehouseDatasetVersion;
use App\Services\SourceAuthorizationGrantService;
use App\Services\SourceIngestionPipelines\IngestionPipelineContext;
use App\Services\SourceIngestionPipelines\SourceIngestionPipelineRunner;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\SimpleExcel\SimpleExcelReader;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class WarehouseCollectionService
{
    public function __construct(
        private readonly SourceAuthorizationGrantService $grants,
        private readonly SourceIngestionPipelineRunner $runner,
    ) {}

    /** @param array<string, mixed> $attributes */
    public function collectOriginal(User $actor, array $attributes, ?UploadedFile $file, ?SourceIngestionPipeline $pipeline = null, ?IngestionPipelineContext $context = null, ?WarehouseDatasetVersion $correction = null): WarehouseDatasetVersion
    {
        Gate::forUser($actor)->authorize('create', SourceSubmission::class);
        if ($correction !== null) {
            $correction = $this->view($actor, $correction);
            abort_unless($correction->source_authorization_grant_id === null && $correction->collected_by_user_id === $actor->id
                && (($correction->source_ingestion_pipeline_id === null && $pipeline === null)
                    || ($correction->source_ingestion_pipeline_id !== null && $pipeline !== null && $pipeline->data_source_id === $correction->edition->series->data_source_id)), 403);
            $attributes['source_name'] = $correction->edition->series->dataSource->name;
            $attributes['series_name'] = $correction->edition->series->name;
            $attributes['coverage'] = $correction->edition->coverage;
        }
        if ($pipeline !== null) {
            Gate::forUser($actor)->authorize('view', $pipeline);
            $attributes['source_name'] = $pipeline->dataSource->name;
        }
        $input = Validator::make([...$attributes, 'file' => $file], [
            'source_name' => ['required', 'string', 'max:255'],
            'series_name' => ['required', 'string', 'max:255'],
            'coverage' => ['required', 'string', 'max:100'],
            'provenance_uri' => ['nullable', 'url', 'max:2048'],
            'file' => ['required', 'file', 'max:102400'],
        ])->validate();
        $format = strtoupper($file->getClientOriginalExtension());
        if ($pipeline !== null) {
            $parser = $pipeline->steps->firstWhere('adapter_key', 'file_parser');
            $configuration = $parser?->getAttribute('configuration');
            $allowedFormats = is_array($configuration) ? ($configuration['allowed_formats'] ?? ['CSV', 'JSON', 'XLSX']) : ['CSV', 'JSON', 'XLSX'];
            if (! is_array($allowedFormats) || ! in_array($format, $allowedFormats, true)) {
                throw ValidationException::withMessages(['file' => 'This source format is not allowed by the selected pipeline.']);
            }
        }
        $mimes = match ($format) {
            'CSV' => ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel'],
            'JSON' => ['application/json', 'text/plain'],
            'XLSX' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
            default => [],
        };
        if (! $file->isValid() || ! $file->getSize() || ! in_array($file->getMimeType(), $mimes, true)) {
            throw ValidationException::withMessages(['file' => 'Upload a non-empty CSV, JSON, or XLSX file with a supported file type.']);
        }
        $payload = $file->get();
        if ($format === 'JSON' && ! json_validate($payload)) {
            throw ValidationException::withMessages(['file' => 'The JSON file is not readable. Check its syntax and try again.']);
        }
        if ($format === 'XLSX') {
            $archive = new \ZipArchive;
            if ($archive->open($file->getRealPath()) !== true) {
                throw ValidationException::withMessages(['file' => 'The XLSX file is not a readable spreadsheet.']);
            }
            $isSpreadsheet = $archive->locateName('[Content_Types].xml') !== false
                && $archive->locateName('xl/workbook.xml') !== false;
            $archive->close();
            if (! $isSpreadsheet) {
                throw ValidationException::withMessages(['file' => 'The XLSX file is not a readable spreadsheet.']);
            }
        }
        $disk = 'local';
        $path = 'warehouse/originals/'.Str::uuid();
        if (! Storage::disk($disk)->put($path, $payload)) {
            throw ValidationException::withMessages(['file' => 'The source file could not be stored. Please try again.']);
        }

        try {
            return DB::transaction(function () use ($actor, $input, $file, $format, $payload, $path, $pipeline, $context, $correction): WarehouseDatasetVersion {
                if ($correction !== null) {
                    $source = $correction->edition->series->dataSource;
                } elseif ($pipeline !== null) {
                    $source = $pipeline->dataSource;
                } else {
                    $owner = SourceOwner::create(['country_code' => $actor->country_code, 'name' => $input['source_name']]);
                    $source = DataSource::create([
                        'data_source_id' => (string) Str::uuid(), 'source_owner_id' => $owner->id,
                        'country_code' => $actor->country_code, 'name' => $input['source_name'], 'status' => 'ACTIVE',
                    ]);
                }
                $series = WarehouseDatasetSeries::query()->firstOrCreate(
                    ['data_source_id' => $source->id, 'name' => $input['series_name']],
                    ['country_code' => $actor->country_code],
                );
                $edition = WarehouseDatasetEdition::query()->firstOrCreate(['warehouse_dataset_series_id' => $series->id, 'coverage' => $input['coverage']]);
                $edition = WarehouseDatasetEdition::query()->whereKey($edition->id)->lockForUpdate()->firstOrFail();

                return $edition->versions()->create([
                    'collected_by_user_id' => $actor->id, 'country_code' => $actor->country_code,
                    'source_ingestion_pipeline_id' => $pipeline?->id,
                    'version_number' => ($edition->versions()->max('version_number') ?? 0) + 1, 'status' => 'PRESERVED', 'format' => $format,
                    'original_filename' => basename(str_replace('\\', '/', $file->getClientOriginalName())),
                    'provenance_uri' => $input['provenance_uri'] ?? null, 'file_path' => $path,
                    'checksum' => hash('sha256', $payload), 'preview' => $context === null ? [] : $context->records,
                    'findings' => $context?->manifest['structural_findings'] ?? [],
                    'pipeline_manifest' => ['collection' => 'original', ...($context === null ? [] : $context->manifest)],
                ]);
            });
        } catch (Throwable $exception) {
            Storage::disk($disk)->delete($path);
            throw $exception;
        }
    }

    /** @param array<string, mixed> $attributes */
    public function collectWithPipeline(User $actor, SourceIngestionPipeline $pipeline, array $attributes, ?UploadedFile $file, ?WarehouseDatasetVersion $correction = null): WarehouseDatasetVersion
    {
        Gate::forUser($actor)->authorize('create', SourceSubmission::class);
        Gate::forUser($actor)->authorize('view', $pipeline);
        if ($correction !== null) {
            $correction = $this->view($actor, $correction);
            abort_unless($correction->source_authorization_grant_id === null && $correction->collected_by_user_id === $actor->id
                && $correction->source_ingestion_pipeline_id !== null && $pipeline->data_source_id === $correction->edition->series->data_source_id, 403);
            $attributes['series_name'] = $correction->edition->series->name;
            $attributes['coverage'] = $correction->edition->coverage;
        }
        Validator::make($attributes, [
            'series_name' => ['required', 'string', 'max:255'],
            'coverage' => ['required', 'string', 'max:100'],
            'provenance_uri' => ['nullable', 'url', 'max:2048'],
        ])->validate();
        $pipeline->loadMissing('steps', 'dataSource');
        if ($pipeline->getRawOriginal('status') !== SourceIngestionPipelineStatus::Active->value) {
            throw ValidationException::withMessages(['pipelineId' => 'Select an active collection pipeline.']);
        }
        $parserConfiguration = $pipeline->steps->firstWhere('adapter_key', 'file_parser')?->getAttribute('configuration') ?? [];
        $acquisition = in_array($pipeline->steps->first()?->adapter_key, ['api_pull', 'sftp_pickup'], true);
        if ($acquisition === ($file !== null)) {
            throw ValidationException::withMessages(['file' => $acquisition ? 'This pipeline retrieves its own source; remove the uploaded file.' : 'Upload a source file for this pipeline.']);
        }
        if ($file !== null) {
            Validator::make(['file' => $file], ['file' => ['required', 'file', 'max:102400']])->validate();
            $context = $this->runner->collect($pipeline, new IngestionPipelineContext(
                $actor, $file->get(), ['format' => strtoupper($file->getClientOriginalExtension())], warehousePreview: $this->lakePreview(...),
            ));
            $context->manifest['parser_configuration'] = $parserConfiguration;

            return $this->collectOriginal($actor, $attributes, $file, $pipeline, $context, $correction);
        }

        $context = $this->runner->collect($pipeline, new IngestionPipelineContext($actor, '', [], warehousePreview: $this->lakePreview(...)));
        $context->manifest['parser_configuration'] = $parserConfiguration;
        $format = strtolower((string) ($context->metadata['format'] ?? ''));
        $temporary = tmpfile();
        if ($temporary === false || fwrite($temporary, $context->payload) !== strlen($context->payload)) {
            throw ValidationException::withMessages(['payload' => 'The collected source could not be prepared for storage.']);
        }
        try {
            $upload = new UploadedFile(stream_get_meta_data($temporary)['uri'], 'collected.'.$format, null, null, true);

            return $this->collectOriginal($actor, $attributes, $upload, $pipeline, $context, $correction);
        } finally {
            fclose($temporary);
        }
    }

    /** @param array<string, mixed> $attributes */
    public function collect(User $actor, array $attributes, ?UploadedFile $file = null): WarehouseDatasetVersion
    {
        $sourceWide = SourceAuthorizationGrant::query()->whereKey($attributes['grant_id'] ?? null)->value('source_wide');
        if ($sourceWide) {
            $attributes['concept'] = '*';
            $attributes['period'] = '*';
            $attributes['geography'] = '*';
        }
        $input = Validator::make($attributes, [
            'grant_id' => ['required', 'integer'],
            'pipeline_id' => ['sometimes', 'required', 'integer'],
            'series_name' => ['required', 'string', 'max:255'],
            'coverage' => ['required', 'string', 'max:100'],
            'concept' => ['required', 'string'],
            'period' => ['required', 'string'],
            'geography' => ['required', 'string'],
            'provenance_uri' => ['nullable', 'url', 'max:2048'],
            'field_descriptions' => ['sometimes', 'array'],
            'field_descriptions.*.name' => ['required', 'string', 'max:100'],
            'field_descriptions.*.meaning' => ['required', 'string', 'max:500'],
            'field_descriptions.*.unit' => ['nullable', 'string', 'max:100'],
            'field_descriptions.*.currency' => ['nullable', 'string', 'max:20'],
        ])->validate();
        $grant = $this->grants->authorizeForStaging($actor, [
            'grant_id' => (int) $input['grant_id'], 'concept' => $input['concept'],
            'period' => $input['period'], 'geography' => $input['geography'],
        ]);
        $pipeline = SourceIngestionPipeline::query()->with('steps')->where('data_source_id', $grant->data_source_id)
            ->where('country_code', config('health_financing.instance.country_code'))->where('status', 'ACTIVE')
            ->when(isset($input['pipeline_id']), fn ($query) => $query->whereKey($input['pipeline_id']))->latest('id')->first();
        if ($pipeline === null) {
            throw ValidationException::withMessages(['grant_id' => 'This source has no active collection pipeline.']);
        }
        $first = $pipeline->steps->first();
        $acquisition = in_array($first?->adapter_key, ['api_pull', 'sftp_pickup'], true);
        if ($acquisition === ($file !== null)) {
            throw ValidationException::withMessages(['file' => $acquisition ? 'This pipeline acquires its own source; do not upload a file.' : 'Upload a file for this source pipeline.']);
        }
        if ($file !== null) {
            Validator::make(['file' => $file], ['file' => ['required', 'file', 'max:102400']])->validate();
        }
        if (! $pipeline->steps->contains('adapter_key', 'file_parser')) {
            throw ValidationException::withMessages(['grant_id' => 'The assigned pipeline needs a file parser before collection.']);
        }
        $context = new IngestionPipelineContext($actor, $file?->get() ?? '', ['format' => strtoupper((string) ($file?->getClientOriginalExtension() ?? ''))], warehousePreview: $this->preview(...));
        $format = $acquisition ? strtoupper((string) data_get($first->configuration, 'format')) : (string) $context->metadata['format'];
        $mimeType = $file?->getMimeType();
        $expectedMimeTypes = match ($format) {
            'CSV' => ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel'],
            'JSON' => ['application/json', 'text/plain'],
            'XLSX' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
            default => [],
        };
        if ($file !== null && $context->payload === '') {
            $preview = [];
            $findings = ['The source is empty. Upload a readable spreadsheet or structured extract.'];
        } elseif ($file !== null && ($mimeType === null || ! in_array($mimeType, $expectedMimeTypes, true))) {
            $preview = [];
            $findings = ['Unsupported format. Configure a CSV, JSON or XLSX source.'];
        } else {
            $context = $this->runner->collect($pipeline, $context);
            $format = strtoupper((string) ($context->metadata['format'] ?? ''));
            $preview = $context->records;
            $findings = $context->manifest['structural_findings'] ?? [];
        }
        if ($pipeline->steps->contains('adapter_key', 'aggregation')) {
            $findings[] = 'This pipeline contains semantic aggregation. A manager must reconfigure it in Data Processing before the dataset is ready.';
        }
        $status = $preview === [] ? 'UNREADABLE' : ($findings === [] ? 'READY' : 'NEEDS_ATTENTION');
        $descriptions = $input['field_descriptions'] ?? [];
        if (count(array_unique(array_column($descriptions, 'name'))) !== count($descriptions)) {
            throw ValidationException::withMessages(['field_descriptions' => 'Field descriptions must name distinct source columns.']);
        }
        if ($preview !== [] && ($missingDescriptions = array_diff(array_column($descriptions, 'name'), array_keys($preview[0]))) !== []) {
            $findings[] = 'Declared source columns are missing: '.implode(', ', $missingDescriptions).'. Preserve this correction and ask a manager to update its field descriptions or mapping before processing.';
            $status = 'NEEDS_ATTENTION';
        }
        $disk = config('filesystems.default');
        $path = 'warehouse/originals/'.Str::uuid();
        Storage::disk($disk)->put($path, $context->payload);

        try {
            return DB::transaction(function () use ($actor, $input, $grant, $pipeline, $context, $format, $file, $path, $preview, $findings, $status): WarehouseDatasetVersion {
                $series = WarehouseDatasetSeries::query()->firstOrCreate(
                    ['data_source_id' => $grant->data_source_id, 'name' => $input['series_name']],
                    ['country_code' => $grant->country_code],
                );
                $edition = WarehouseDatasetEdition::query()->firstOrCreate([
                    'warehouse_dataset_series_id' => $series->id, 'coverage' => $input['coverage'],
                ]);
                $edition = WarehouseDatasetEdition::query()->whereKey($edition->id)->lockForUpdate()->firstOrFail();
                if ($edition->versions()->exists() && $preview !== []) {
                    $columns = collect($preview)->flatMap(fn (array $record): array => array_keys($record))->unique()->all();
                    $missing = array_diff($columns, array_column($input['field_descriptions'] ?? [], 'name'));
                    if ($missing !== []) {
                        $findings[] = 'Corrected source columns need meaning descriptions: '.implode(', ', $missing).'. Collect a fully described correction before processing.';
                        $status = 'NEEDS_ATTENTION';
                    }
                }

                return $edition->versions()->create([
                    'source_ingestion_pipeline_id' => $pipeline->id,
                    'source_authorization_grant_id' => $grant->id,
                    'collected_by_user_id' => $actor->id,
                    'country_code' => $grant->country_code,
                    'version_number' => ($edition->versions()->max('version_number') ?? 0) + 1,
                    'status' => $status,
                    'format' => $format,
                    'original_filename' => $file?->getClientOriginalName(),
                    'provenance_uri' => $input['provenance_uri'] ?? null,
                    'file_path' => $path,
                    'checksum' => hash('sha256', $context->payload),
                    'preview' => $preview,
                    'findings' => $findings,
                    'pipeline_manifest' => [...$context->manifest, 'field_descriptions' => $input['field_descriptions'] ?? [], 'pipeline_id' => $pipeline->pipeline_id, 'pipeline_version' => $pipeline->version,
                        'parser_configuration' => $pipeline->steps->firstWhere('adapter_key', 'file_parser')->configuration ?? []],
                    'authorized_scope' => ['concept' => $input['concept'], 'period' => $input['period'], 'geography' => $input['geography']],
                ]);
            });
        } catch (Throwable $exception) {
            Storage::disk($disk)->delete($path);

            throw $exception;
        }
    }

    /** @param array<int, array<string, mixed>> $fieldDescriptions */
    public function collectGrantCorrection(User $actor, WarehouseDatasetVersion $original, ?UploadedFile $file, ?string $provenanceUri, array $fieldDescriptions): WarehouseDatasetVersion
    {
        Gate::forUser($actor)->authorize('create', SourceSubmission::class);
        $original = $this->view($actor, $original);
        abort_if($original->source_authorization_grant_id === null || $original->getAttribute('audit_redacted') === true, 403);
        $scope = $original->authorized_scope ?? [];

        return $this->collect($actor, [
            'grant_id' => $original->source_authorization_grant_id,
            'series_name' => $original->edition->series->name,
            'coverage' => $original->edition->coverage,
            'concept' => $scope['concept'] ?? null,
            'period' => $scope['period'] ?? null,
            'geography' => $scope['geography'] ?? null,
            'provenance_uri' => $provenanceUri,
            'field_descriptions' => $fieldDescriptions,
        ], $file);
    }

    public function canCollectCorrection(User $actor, WarehouseDatasetVersion $version): bool
    {
        if (Gate::forUser($actor)->denies('create', SourceSubmission::class) || $version->getAttribute('audit_redacted') === true) {
            return false;
        }
        if ($version->source_authorization_grant_id === null) {
            return $version->collected_by_user_id === $actor->id;
        }
        $scope = $version->authorized_scope ?? [];
        try {
            $this->grants->authorizeForStaging($actor, [
                'grant_id' => $version->source_authorization_grant_id,
                'concept' => $scope['concept'] ?? '',
                'period' => $scope['period'] ?? '',
                'geography' => $scope['geography'] ?? '',
            ]);

            return true;
        } catch (AuthorizationException|ValidationException) {
            return false;
        }
    }

    public function selectCurrent(User $actor, WarehouseDatasetEdition $edition, WarehouseDatasetVersion $version): void
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code') && $actor->hasRole('administrator') && $actor->hasPermissionTo('manage:ingestion-pipelines'), 403);
        abort_unless($edition->series?->country_code === $actor->country_code && $version->warehouse_dataset_edition_id === $edition->id, 404);
        if ($version->status !== 'READY') {
            throw ValidationException::withMessages(['version' => 'Only ready versions can be selected as current.']);
        }
        $edition->update(['current_version_id' => $version->id]);
    }

    public function view(User $actor, WarehouseDatasetVersion $version): WarehouseDatasetVersion
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code') && $version->country_code === $actor->country_code, 403);
        if ($version->source_authorization_grant_id === null) {
            abort_unless($version->collected_by_user_id === $actor->id, 403);

            return $version->load('edition.series.dataSource');
        }
        $grant = $version->grant;
        $available = $grant !== null && SourceAuthorizationGrant::query()->whereKey($grant->id)->where('status', 'ACTIVE')
            ->where('effective_from', '<=', now())
            ->where(fn ($dates) => $dates->whereNull('effective_until')->orWhere('effective_until', '>=', now()))
            ->whereJsonContains('operations', 'access')->exists()
            && ! $this->grants->isUseWithdrawn((int) $grant->id, $version->authorized_scope ?? [], 'access');
        abort_unless($actor->hasPermissionTo('manage:ingestion-pipelines')
            || ($available && $grant->authorizedUsers()->whereKey($actor->id)->exists()), 403);

        if (! $available) {
            $version->setAttribute('preview', []);
            $version->setAttribute('audit_redacted', true);
        }

        return $version->load('edition.series.dataSource');
    }

    /** @return Collection<int, SourceAuthorizationGrant> */
    public function availableGrants(User $actor): Collection
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code'), 403);

        return SourceAuthorizationGrant::query()->with('dataSource.ingestionPipelines.steps')
            ->where('country_code', $actor->country_code)->where('status', 'ACTIVE')->whereJsonContains('operations', 'staging')
            ->where('effective_from', '<=', now())
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>=', now()))
            ->whereHas('authorizedUsers', fn ($query) => $query->whereKey($actor->id))
            ->get()->filter(fn (SourceAuthorizationGrant $grant): bool => $grant->dataSource?->ingestionPipelines->contains('status', SourceIngestionPipelineStatus::Active) ?? false);
    }

    /** @return Collection<int, WarehouseDatasetVersion> */
    public function catalogue(User $actor): Collection
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code'), 403);
        $manager = $actor->hasPermissionTo('manage:ingestion-pipelines');

        return WarehouseDatasetVersion::query()->with('edition.series.dataSource', 'grant')
            ->where('country_code', $actor->country_code)
            ->when($manager, fn ($query) => $query->where(fn ($access) => $access
                ->whereNotNull('source_authorization_grant_id')
                ->orWhere('collected_by_user_id', $actor->id)))
            ->when(! $manager, fn ($query) => $query->where(fn ($access) => $access->where(fn ($own) => $own->whereNull('source_authorization_grant_id')->where('collected_by_user_id', $actor->id))->orWhereHas('grant', fn ($grant) => $grant->where('status', 'ACTIVE')->whereJsonContains('operations', 'access')
                ->where('effective_from', '<=', now())->where(fn ($dates) => $dates->whereNull('effective_until')->orWhere('effective_until', '>=', now()))
                ->whereHas('authorizedUsers', fn ($users) => $users->whereKey($actor->id)))))
            ->latest('id')->limit(100)->get()
            ->filter(fn (WarehouseDatasetVersion $version): bool => $version->source_authorization_grant_id === null ? $version->collected_by_user_id === $actor->id : ($manager
                || ! $this->grants->isUseWithdrawn((int) $version->source_authorization_grant_id, $version->authorized_scope ?? [], 'access')))
            ->map(fn (WarehouseDatasetVersion $version): WarehouseDatasetVersion => $manager ? $this->view($actor, $version) : $version)->values();
    }

    public function download(User $actor, WarehouseDatasetVersion $version): BinaryFileResponse|StreamedResponse
    {
        $this->view($actor, $version);
        abort_if($version->getAttribute('audit_redacted') === true, 403);

        $disk = $version->source_authorization_grant_id === null ? 'local' : config('filesystems.default');

        return Storage::disk($disk)->download($version->file_path, $version->original_filename ?? 'dataset.'.$version->format);
    }

    /** @return array<int, array{record: array<string, mixed>, locator: string}> */
    public function processingRecords(User $actor, WarehouseDatasetVersion $version): array
    {
        $this->authorizeProcessing($actor, $version);
        if ($version->status !== 'READY') {
            throw ValidationException::withMessages(['inputs' => 'Only ready Warehouse versions can be processed. '.implode(' ', $version->findings ?? [])]);
        }
        if (! Storage::disk(config('filesystems.default'))->exists($version->file_path)) {
            throw ValidationException::withMessages(['inputs' => 'The preserved source file is missing. Restore the Warehouse original before retrying.']);
        }
        $payload = Storage::disk(config('filesystems.default'))->get($version->file_path);
        if (hash('sha256', $payload) !== $version->checksum) {
            throw ValidationException::withMessages(['inputs' => 'The preserved input checksum does not match its recorded version. Restore the Warehouse original before retrying.']);
        }
        $configuration = $version->getAttribute('pipeline_manifest')['parser_configuration'] ?? [];
        try {
            [$records, $findings, $locators] = $this->preview($payload, $version->format, $configuration, null);
        } catch (Throwable) {
            throw ValidationException::withMessages(['inputs' => 'The preserved '.$version->format.' input could not be decoded with its pinned parser configuration. Ask a manager to correct the parser and recollect this dataset.']);
        }
        if ($findings !== [] || count($records) > 10000) {
            throw ValidationException::withMessages(['inputs' => 'The input has structural findings or exceeds the 10,000-record processing limit.']);
        }

        return array_map(fn (array $record, string $locator): array => ['record' => $record, 'locator' => $locator], $records, $locators);
    }

    public function authorizeProcessing(User $actor, WarehouseDatasetVersion $version): void
    {
        $this->view($actor, $version);
        $scope = $version->authorized_scope;
        if (! is_array($scope) || ! isset($scope['concept'], $scope['period'], $scope['geography'])) {
            throw ValidationException::withMessages(['inputs' => 'The collected version has no recorded authorization scope. Recollect it before processing.']);
        }
        $this->grants->authorizeForTransformation($actor, [
            'grant_id' => $version->source_authorization_grant_id,
            'concept' => $scope['concept'], 'period' => $scope['period'], 'geography' => $scope['geography'],
        ]);
    }

    public function authorizeResultDisclosure(User $actor, WarehouseDatasetVersion $version): void
    {
        $this->view($actor, $version);
        abort_if($version->getAttribute('audit_redacted') === true, 403, 'The source authorization is no longer valid.');
        if ($this->grants->isUseWithdrawn((int) $version->source_authorization_grant_id, $version->authorized_scope ?? [], 'reuse')) {
            throw new AuthorizationException('Downstream reuse of this source has been withdrawn.');
        }
    }

    public function processingVersion(User $actor, int $versionId): WarehouseDatasetVersion
    {
        return $this->view($actor, WarehouseDatasetVersion::findOrFail($versionId));
    }

    /** @return array{grant_id: int, scope: array<string, string>, terms: string} */
    public function exchangeConditions(User $actor, int $versionId): array
    {
        $version = $this->processingVersion($actor, $versionId);
        $this->authorizeProcessing($actor, $version);

        $condition = ['grant_id' => $version->source_authorization_grant_id, 'scope' => $version->authorized_scope, 'terms' => $version->grant->data_usage_terms];
        $this->authorizeExchangeReuse($actor, $condition);

        return $condition;
    }

    /** @param array{grant_id: int, scope: array<string, string>, terms: string} $condition */
    public function authorizeExchangeAccess(User $actor, array $condition, bool $export = false): void
    {
        $this->grants->authorize($actor, [...$condition['scope'], 'grant_id' => $condition['grant_id'], 'operation' => 'access']);
        $this->authorizeExchangeReuse($actor, $condition);
        if ($export) {
            $this->grants->authorize($actor, [...$condition['scope'], 'grant_id' => $condition['grant_id'], 'operation' => 'export']);
        }
    }

    /** @param array{grant_id: int, scope: array<string, string>, terms: string} $condition */
    public function authorizeExchangeTransformation(User $actor, array $condition): void
    {
        $this->grants->authorizeForTransformation($actor, [...$condition['scope'], 'grant_id' => $condition['grant_id']]);
    }

    /** @param array{grant_id: int, scope: array<string, string>, terms: string} $condition */
    private function authorizeExchangeReuse(User $actor, array $condition): void
    {
        $this->grants->authorize($actor, [...$condition['scope'], 'grant_id' => $condition['grant_id'], 'operation' => 'reuse']);
    }

    /** @param array<string, mixed> $configuration @return array{array<int, array<string, mixed>>, array<int, string>} */
    private function lakePreview(string $payload, string $format, array $configuration): array
    {
        if (strlen($payload) > 5 * 1024 * 1024) {
            return [[], ['The source is too large for a collection preview. Download the original to inspect it.']];
        }

        [$records, $findings] = $this->preview($payload, $format, $configuration, bounded: true);
        if (json_encode($records) === false || json_encode($findings) === false) {
            return [[], ['The parser preview contains text that is not UTF-8. Download the original to inspect it.']];
        }

        return [$records, $findings];
    }

    /** @param array<string, mixed> $configuration @return array{array<int, array<string, mixed>>, array<int, string>, array<int, string>} */
    private function preview(string $payload, string $format, array $configuration, ?int $limit = 10, bool $bounded = false): array
    {
        $locators = [];
        if ($format === 'JSON') {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $records = data_get($decoded, $configuration['records_path'] ?? 'records') ?? $decoded;
            if (! is_array($records) || ! array_is_list($records)) {
                return [[], ['JSON must contain a list of records.'], []];
            }
            if ($limit === null) {
                foreach ($records as $index => $record) {
                    $locators[] = 'json:'.($configuration['records_path'] ?? 'records').':'.$index;
                }
            }
        } elseif ($format === 'CSV') {
            $stream = fopen('php://temp', 'w+');
            if ($stream === false) {
                throw new \RuntimeException('Unable to read CSV.');
            }
            fwrite($stream, $payload);
            rewind($stream);
            $records = [];
            $findings = [];
            try {
                $headerRow = max(1, (int) ($configuration['header_row'] ?? 1));
                for ($line = 1; $line < $headerRow; $line++) {
                    fgetcsv($stream);
                }
                $headers = fgetcsv($stream) ?: [];
                if (in_array('', $headers, true) || count(array_unique($headers)) !== count($headers)) {
                    $findings[] = 'Header contains empty or duplicate column names.';
                }
                $row = $headerRow;
                while (true) {
                    if ($bounded && (count($records) >= 10 || count($findings) >= 10)) {
                        break;
                    }
                    $offset = ftell($stream);
                    $values = fgetcsv($stream);
                    if ($values === false) {
                        break;
                    }
                    $row++;
                    if ($values === [null]) {
                        continue;
                    }
                    if (count($values) !== count($headers)) {
                        $findings[] = 'Row '.$row.' has a different column count.';

                        continue;
                    }
                    if ($limit === null || count($records) < $limit) {
                        if ($limit === null) {
                            $locators[] = 'csv:byte:'.$offset;
                        }
                        $records[] = array_combine($headers, $values);
                    }
                }
            } finally {
                fclose($stream);
            }
        } else {
            $path = tempnam(sys_get_temp_dir(), 'warehouse-');
            if ($path === false) {
                throw new \RuntimeException('Unable to prepare spreadsheet.');
            }
            $xlsx = $path.'.xlsx';
            file_put_contents($xlsx, $payload);
            @unlink($path);
            try {
                $reader = SimpleExcelReader::create($xlsx);
                if (! $bounded) {
                    $reader = $reader->trimHeaderRow()->trimValues();
                }
                if (filled($configuration['sheet_name'] ?? null)) {
                    $reader = $reader->fromSheetName($configuration['sheet_name']);
                }
                if (($configuration['header_row'] ?? 1) > 1) {
                    $reader = $reader->headerOnRow((int) $configuration['header_row'] - 1);
                }
                $records = [];
                $findings = [];
                $headers = [];
                foreach ($reader->getRows() as $index => $row) {
                    if ($bounded && (count($records) >= 10 || count($findings) >= 10)) {
                        break;
                    }
                    if ($headers === []) {
                        $headers = array_keys($row);
                    } elseif (array_keys($row) !== $headers) {
                        $findings[] = 'Row '.($index + 2).' has different columns from the first row.';
                    }
                    if ($limit === null || count($records) < $limit) {
                        if ($limit === null) {
                            $locators[] = 'xlsx:'.($configuration['sheet_name'] ?? 'first-sheet').':row:'.($index + (int) ($configuration['header_row'] ?? 1) + 1);
                        }
                        $records[] = $row;
                    }
                }
            } finally {
                @unlink($xlsx);
            }
        }
        $findings ??= [];
        if ($records === []) {
            $findings[] = 'No data rows were found. Check the configured sheet and header row.';
        }
        $headers = [];
        foreach ($records as $index => $record) {
            if (! is_array($record) || array_is_list($record)) {
                $findings[] = 'Row '.($index + 1).' is not a keyed record.';

                continue;
            }
            if ($headers === []) {
                $headers = array_keys($record);
            } elseif (array_keys($record) !== $headers) {
                $findings[] = 'Row '.($index + 1).' has different columns from the first row.';
            }
        }

        $mapping = $configuration['field_mapping'] ?? [];
        $preview = array_slice(array_values(array_filter($records, 'is_array')), 0, $limit);
        if (is_array($mapping)) {
            $preview = array_map(function (array $record) use ($mapping): array {
                foreach ($mapping as $target => $source) {
                    if (is_string($target) && is_string($source) && data_get($record, $source) !== null) {
                        $record[$target] = data_get($record, $source);
                    }
                }

                return $record;
            }, $preview);
        }

        return [$preview, array_values(array_unique($findings)), $locators];
    }
}
