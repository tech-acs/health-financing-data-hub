<?php

namespace App\Services\Processing;

use App\Jobs\PrepareTabularDataset;
use App\Models\BuiltInPipelineRun;
use App\Models\ExchangeDataset;
use App\Models\TabularPreparationRevision;
use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use App\Services\Exchange\ExchangeDatasetService;
use App\Services\SourceAuthorizationGrantService;
use App\Services\Warehouse\WarehouseCollectionService;
use Composer\InstalledVersions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class TabularPreparationService
{
    public function __construct(private readonly WarehouseCollectionService $lake, private readonly RawRecordReader $reader, private readonly TabularValueConverter $values, private readonly SourceAuthorizationGrantService $grants) {}

    /** @return Collection<int, TabularPreparationRevision> */
    public function revisions(User $actor): Collection
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code'), 403);

        return TabularPreparationRevision::query()->where('country_code', $actor->country_code)->latest('id')->get()
            ->filter(function (TabularPreparationRevision $revision) use ($actor): bool {
                try {
                    $this->revision($actor, $revision);

                    return true;
                } catch (AuthorizationException|HttpException|ValidationException) {
                    return false;
                }
            })->values();
    }

    public function revision(User $actor, TabularPreparationRevision $revision): TabularPreparationRevision
    {
        abort_unless($revision->country_code === $actor->country_code && $revision->status !== 'PURGED', 403);
        if ($revision->status === 'DRAFT') {
            $this->authorizeManager($actor);
        }
        $this->referenceVersions($actor, $revision);

        return $revision;
    }

    /** @return Collection<int, WarehouseDatasetVersion> */
    public function referenceVersions(User $actor, TabularPreparationRevision $revision, bool $disclosureOnly = false): Collection
    {
        $references = collect();
        $visited = [];
        do {
            abort_unless($revision->country_code === $actor->country_code && $revision->status !== 'PURGED' && ! isset($visited[$revision->id]), 403);
            $visited[$revision->id] = true;
            $input = WarehouseDatasetVersion::findOrFail($revision->reference_version_id);
            $this->authorizeInput($actor, $input, $disclosureOnly);
            $references->put($input->id, $input);
            $parent = $revision->configuration['copied_from_revision_id'] ?? null;
            if ($parent === null) {
                break;
            }
            abort_unless(is_int($parent) && $parent < $revision->id, 403);
            $revision = TabularPreparationRevision::findOrFail($parent);
        } while (true);

        return $references->values();
    }

    /** @return Collection<int, TabularPreparationRevision> */
    public function successors(User $actor, TabularPreparationRevision $revision): Collection
    {
        $this->revision($actor, $revision);
        $descendants = [$revision->id => true];
        $candidates = TabularPreparationRevision::query()
            ->where('country_code', $actor->country_code)
            ->where('id', '>', $revision->id)->orderBy('id')->get();
        foreach ($candidates as $candidate) {
            if (isset($descendants[$candidate->configuration['copied_from_revision_id'] ?? 0])) {
                $descendants[$candidate->id] = true;
            }
        }

        return $this->revisions($actor)->filter(fn (TabularPreparationRevision $candidate): bool => $candidate->status === 'AVAILABLE'
            && $candidate->warehouse_dataset_series_id === $revision->warehouse_dataset_series_id
            && $candidate->id !== $revision->id && isset($descendants[$candidate->id]))->values();
    }

    /** @return Collection<int, BuiltInPipelineRun> */
    public function runs(User $actor): Collection
    {
        $this->expire();

        return BuiltInPipelineRun::query()->where('pipeline', 'tabular')->where('country_code', $actor->country_code)
            ->when(! Gate::forUser($actor)->allows('manage:ingestion-pipelines'), fn ($query) => $query->where('executed_by_user_id', $actor->id))
            ->lazyByIdDesc(100)->map(function (BuiltInPipelineRun $run) use ($actor): ?BuiltInPipelineRun {
                try {
                    return $this->view($actor, $run);
                } catch (AuthorizationException|HttpException|ValidationException) {
                    return null;
                }
            })->filter()->take(50)->collect()->values();
    }

    public function execute(User $actor, int $versionId, TabularPreparationRevision $revision): BuiltInPipelineRun
    {
        Gate::forUser($actor)->authorize('execute:tabular-preparation');
        $input = WarehouseDatasetVersion::findOrFail($versionId);
        $revision = $revision->fresh();
        $this->authorizePair($actor, $input, $revision);
        $limits = config('tabular.limits');
        $limits['seconds'] = min(300, max(1, $limits['seconds']));
        $run = Cache::lock('tabular-run-admission', 15)->block(5, function () use ($actor, $input, $revision, $limits): BuiltInPipelineRun {
            $this->expire();
            $active = BuiltInPipelineRun::query()->where('pipeline', 'tabular')->whereIn('status', ['QUEUED', 'RUNNING']);
            if ((clone $active)->where('executed_by_user_id', $actor->id)->count() >= $limits['per_user']
                || $active->count() >= $limits['per_instance']) {
                throw ValidationException::withMessages(['run' => 'The active preparation limit has been reached. Wait or cancel a run before explicitly starting another.']);
            }

            return BuiltInPipelineRun::create([
                'country_code' => $actor->country_code, 'executed_by_user_id' => $actor->id,
                'warehouse_dataset_version_id' => $input->id, 'tabular_preparation_revision_id' => $revision->id,
                'pipeline' => 'tabular', 'pipeline_version' => '1.0.0', 'configuration_version' => $revision->content_hash,
                'configuration' => $revision->configuration, 'input_checksum' => $input->checksum,
                'status' => 'QUEUED', 'output' => [], 'findings' => [], 'statistics' => ['scan_complete' => false],
                'deadline_at' => now()->addSeconds($limits['seconds']),
                'runtime' => ['limits' => $limits, 'schema_version' => $revision->schema_version,
                    'input' => ['series_id' => $input->edition->warehouse_dataset_series_id, 'edition_id' => $input->warehouse_dataset_edition_id,
                        'version_id' => $input->id, 'disk' => $input->storageDisk(), 'path' => $input->file_path, 'checksum' => $input->checksum]],
            ]);
        });
        try {
            PrepareTabularDataset::dispatch($run->id)->afterCommit();
        } catch (\Throwable $exception) {
            $this->interrupt($run->id);
            throw $exception;
        }

        return $run;
    }

    public function process(int $runId): void
    {
        $this->expire();
        $claimed = BuiltInPipelineRun::query()->whereKey($runId)->where('pipeline', 'tabular')->where('status', 'QUEUED')
            ->where('deadline_at', '>', now())->update(['status' => 'RUNNING', 'started_at' => now()]);
        if ($claimed === 0) {
            return;
        }
        $run = BuiltInPipelineRun::findOrFail($runId);
        try {
            $actor = User::findOrFail($run->executed_by_user_id);
            Gate::forUser($actor)->authorize('execute:tabular-preparation');
            $revision = TabularPreparationRevision::findOrFail($run->tabular_preparation_revision_id);
            $this->authorizePair($actor, $run->input, $revision);
            $runtime = $run->getAttribute('runtime');
            $runtime['versions'] = ['pipeline' => '1.0.0', 'parser' => RawRecordReader::STRICT_CSV_VERSION, 'php' => PHP_VERSION,
                'framework' => InstalledVersions::getPrettyVersion('laravel/framework')];
            BuiltInPipelineRun::query()->whereKey($runId)->where('status', 'RUNNING')->update(['runtime' => json_encode($runtime, JSON_THROW_ON_ERROR)]);
            if ($runtime['input']['disk'] !== $run->input->storageDisk() || $runtime['input']['path'] !== $run->input->file_path
                || ! hash_equals($run->input_checksum, $run->input->checksum) || ! hash_equals($run->configuration_version, $revision->content_hash)) {
                throw new \RuntimeException('Pinned input or configuration identity changed.');
            }
            $result = $this->prepare($run->input, $run->getAttribute('configuration'), $runtime['limits'], false, function () use ($runId): void {
                $current = BuiltInPipelineRun::findOrFail($runId);
                if ($current->status !== 'RUNNING' || $current->getAttribute('deadline_at')->isPast()) {
                    throw new \RuntimeException('interrupted: This run was cancelled, interrupted or exceeded its deadline.');
                }
            });
            $actor = $actor->fresh();
            Gate::forUser($actor)->authorize('execute:tabular-preparation');
            $this->authorizePair($actor, $run->input->fresh(), $revision->fresh());
            $successful = $result['scan_complete'] && $result['issue_counts'] === [] && $result['rows'] !== [];
            $statistics = $result;
            unset($statistics['rows'], $statistics['findings']);
            if (! $successful) {
                $statistics['diagnostic_sample'] = array_slice($result['rows'], 0, 100);
            }
            $updated = DB::transaction(function () use ($runId, $successful, $result, $statistics, $actor, $run): int {
                $updated = BuiltInPipelineRun::query()->whereKey($runId)->where('status', 'RUNNING')->where('deadline_at', '>', now())->update([
                    'status' => $successful ? 'SUCCEEDED' : 'FAILED', 'completed_at' => now(),
                    'output' => json_encode($successful ? $result['rows'] : [], JSON_THROW_ON_ERROR),
                    'findings' => json_encode($result['findings'], JSON_THROW_ON_ERROR),
                    'statistics' => json_encode($statistics, JSON_THROW_ON_ERROR),
                ]);
                if ($updated !== 0 && $successful && $run->input->source_authorization_grant_id !== null) {
                    app(ExchangeDatasetService::class)->queueBuiltIn($actor, BuiltInPipelineRun::findOrFail($runId));
                }

                return $updated;
            });
            if ($updated === 0) {
                $this->expire();
                $statistics['scan_complete'] = false;
                $statistics['diagnostic_sample'] = array_slice($result['rows'], 0, 100);
                $terminal = BuiltInPipelineRun::query()->whereKey($runId)->whereIn('status', ['CANCELLED', 'TIMED_OUT'])->first();
                if ($terminal !== null) {
                    $existingFindings = $terminal->getAttribute('findings');
                    $existingFindings = is_array($existingFindings) ? $existingFindings : [];
                    foreach ($existingFindings as $finding) {
                        if (isset($finding['code'])) {
                            $code = $finding['code'];
                            $statistics['issue_counts'][$code] = ($statistics['issue_counts'][$code] ?? 0) + 1;
                        }
                    }
                    $statistics['findings_truncated'] = $statistics['findings_truncated'] || count($existingFindings) + count($result['findings']) > 1000;
                    BuiltInPipelineRun::query()->whereKey($runId)->where('status', $terminal->status)->update([
                        'findings' => json_encode(array_slice([...$existingFindings, ...$result['findings']], 0, 1000), JSON_THROW_ON_ERROR),
                        'statistics' => json_encode($statistics, JSON_THROW_ON_ERROR),
                    ]);
                }
            }
        } catch (\RuntimeException|ValidationException $exception) {
            $this->fail($runId, $exception->getMessage());
        } catch (\Throwable $exception) {
            $this->interrupt($runId);
        }
        $this->expire();
    }

    public function interrupt(int $runId): void
    {
        BuiltInPipelineRun::query()->whereKey($runId)->where('pipeline', 'tabular')->whereIn('status', ['QUEUED', 'RUNNING'])->update([
            'status' => 'FAILED', 'completed_at' => now(), 'output' => '[]',
            'findings' => json_encode([['code' => 'interrupted', 'severity' => 'blocking', 'message' => 'Execution was interrupted or authorization changed. Check current access and explicitly start a new run.']], JSON_THROW_ON_ERROR),
        ]);
    }

    private function fail(int $runId, string $message): void
    {
        BuiltInPipelineRun::query()->whereKey($runId)->where('pipeline', 'tabular')->where('status', 'RUNNING')->update([
            'status' => 'FAILED', 'completed_at' => now(), 'output' => '[]',
            'findings' => json_encode([['code' => 'input_incompatible', 'severity' => 'blocking',
                'message' => mb_substr($message, 0, 500)]], JSON_THROW_ON_ERROR),
        ]);
    }

    public function expire(): void
    {
        BuiltInPipelineRun::query()->where('pipeline', 'tabular')->whereIn('status', ['QUEUED', 'RUNNING'])
            ->where('deadline_at', '<=', now())->lazyById()->each(function (BuiltInPipelineRun $run): void {
                $statistics = $run->getAttribute('statistics');
                $statistics = is_array($statistics) ? $statistics : [];
                $statistics['scan_complete'] = false;
                $statistics['issue_counts']['deadline'] = ($statistics['issue_counts']['deadline'] ?? 0) + 1;
                BuiltInPipelineRun::query()->whereKey($run->id)->whereIn('status', ['QUEUED', 'RUNNING'])
                    ->where('deadline_at', '<=', now())->update([
                        'status' => 'TIMED_OUT', 'completed_at' => now(), 'output' => '[]',
                        'findings' => json_encode([['code' => 'deadline', 'severity' => 'blocking', 'message' => 'The execution deadline expired. Explicitly start a new run to retry.']], JSON_THROW_ON_ERROR),
                        'statistics' => json_encode($statistics, JSON_THROW_ON_ERROR),
                    ]);
            });
    }

    public function view(User $actor, BuiltInPipelineRun $run): BuiltInPipelineRun
    {
        $run = $run->fresh();
        abort_unless($actor->country_code === config('health_financing.instance.country_code')
            && $run->pipeline === 'tabular' && $actor->country_code === $run->country_code
            && ($run->executed_by_user_id === $actor->id || Gate::forUser($actor)->allows('manage:ingestion-pipelines')), 403);
        $this->expire();

        try {
            $this->authorizeInput($actor, $run->input, disclosureOnly: true);
            $this->authorizeRunReference($actor, $run, disclosureOnly: true);

            return $run->refresh()->setAttribute('audit_redacted', false);
        } catch (AuthorizationException|HttpException|ValidationException $exception) {
            if ($run->executed_by_user_id === $actor->id || ! Gate::forUser($actor)->allows('manage:ingestion-pipelines')) {
                throw $exception;
            }
            $this->authorizePrivateRunMetadata($actor, $run);
            $safe = new BuiltInPipelineRun;
            $safe->setRawAttributes(collect($run->fresh()->getAttributes())->only([
                'id', 'country_code', 'executed_by_user_id', 'pipeline', 'status', 'created_at', 'updated_at', 'started_at', 'completed_at',
            ])->all());
            $safe->exists = true;

            return $safe->setAttribute('audit_redacted', true);
        }
    }

    private function authorizePrivateRunMetadata(User $actor, BuiltInPipelineRun $run): void
    {
        $input = $run->input;
        abort_if($input === null || ($input->source_authorization_grant_id === null && $input->collected_by_user_id !== $actor->id), 403);
        $revision = TabularPreparationRevision::findOrFail($run->tabular_preparation_revision_id);
        $visited = [];
        do {
            abort_unless($revision->country_code === $actor->country_code && $revision->status !== 'PURGED' && ! isset($visited[$revision->id]), 403);
            $visited[$revision->id] = true;
            $reference = WarehouseDatasetVersion::findOrFail($revision->reference_version_id);
            abort_if($reference->country_code !== $actor->country_code
                || ($reference->source_authorization_grant_id === null && $reference->collected_by_user_id !== $actor->id), 403);
            $parent = $revision->configuration['copied_from_revision_id'] ?? null;
            if ($parent === null) {
                break;
            }
            abort_unless(is_int($parent) && $parent < $revision->id, 403);
            $revision = TabularPreparationRevision::findOrFail($parent);
        } while (true);
    }

    public function cancel(User $actor, BuiltInPipelineRun $run): void
    {
        $run = $run->fresh();
        abort_unless($actor->country_code === config('health_financing.instance.country_code')
            && $run->country_code === $actor->country_code && $run->pipeline === 'tabular', 403);
        if ($run->executed_by_user_id !== $actor->id) {
            $run = $this->view($actor, $run);
            abort_if($run->getAttribute('audit_redacted'), 403);
            Gate::forUser($actor)->authorize('execute:tabular-preparation');
            $this->authorizeInput($actor, $run->input);
            $this->authorizeRunReference($actor, $run);
        }
        BuiltInPipelineRun::query()->whereKey($run->id)->whereIn('status', ['QUEUED', 'RUNNING'])->update([
            'status' => 'CANCELLED', 'completed_at' => now(), 'output' => '[]',
        ]);
    }

    public function authorizeAdmission(User $actor, BuiltInPipelineRun $run): void
    {
        $this->authorizeInput($actor, $run->input);
        $this->authorizeRunReference($actor, $run);
        abort_unless($actor->country_code === $run->country_code, 403);
        if ($run->status !== 'SUCCEEDED' || $run->pipeline_version !== '1.0.0' || $run->output === []
            || ! ($run->getAttribute('statistics')['scan_complete'] ?? false) || $run->getAttribute('findings') !== []) {
            throw ValidationException::withMessages(['admission' => 'Only a complete successful nonempty candidate without blocking findings can be admitted.']);
        }
        $identity = $run->getAttribute('runtime')['input'] ?? [];
        if (($identity['disk'] ?? null) !== $run->input->storageDisk()
            || ($identity['path'] ?? null) !== $run->input->file_path
            || ! hash_equals($run->input_checksum, $run->input->checksum)) {
            throw ValidationException::withMessages(['admission' => 'Pinned input storage identity changed; admission is blocked.']);
        }
        $stream = Storage::disk($identity['disk'])->readStream($identity['path']);
        if (! is_resource($stream)) {
            throw ValidationException::withMessages(['admission' => 'Pinned original is unavailable; admission is blocked.']);
        }
        try {
            $hash = hash_init('sha256');
            $bytes = 0;
            while (! feof($stream)) {
                $chunk = fread($stream, 8192);
                if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                    throw ValidationException::withMessages(['admission' => 'Pinned original could not be read; admission is blocked.']);
                }
                $bytes += strlen($chunk);
                if ($bytes > 10 * 1024 * 1024) {
                    throw ValidationException::withMessages(['admission' => 'Pinned original exceeds the processing limit; admission is blocked.']);
                }
                hash_update($hash, $chunk);
            }
            if (! hash_equals($run->input_checksum, hash_final($hash))) {
                throw ValidationException::withMessages(['admission' => 'Pinned original checksum differs; admission is blocked.']);
            }
        } finally {
            fclose($stream);
        }
    }

    private function authorizeRunReference(User $actor, BuiltInPipelineRun $run, bool $disclosureOnly = false): void
    {
        $this->referenceVersions($actor, TabularPreparationRevision::findOrFail($run->tabular_preparation_revision_id), $disclosureOnly);
    }

    /** @return array<string, mixed> */
    public function preview(User $actor, int $versionId, TabularPreparationRevision $revision): array
    {
        $this->authorizePreviewCapability($actor, $revision);
        $input = WarehouseDatasetVersion::findOrFail($versionId);
        $revision = $revision->fresh();
        $this->authorizePair($actor, $input, $revision, preview: true);
        $result = $this->prepare($input, $revision->configuration, config('tabular.limits'), true, static function (): void {});
        $this->authorizePair($actor, $input->fresh(), $revision, preview: true);

        return $result;
    }

    public function authorizePreview(User $actor, int $versionId, TabularPreparationRevision $revision): void
    {
        $this->authorizePreviewCapability($actor, $revision);
        $this->authorizePair($actor, WarehouseDatasetVersion::findOrFail($versionId), $revision, preview: true);
    }

    private function authorizePreviewCapability(User $actor, TabularPreparationRevision $revision): void
    {
        if ($revision->status === 'DRAFT' && Gate::forUser($actor)->allows('manage:ingestion-pipelines')) {
            return;
        }
        Gate::forUser($actor)->authorize('execute:tabular-preparation');
    }

    private function authorizePair(User $actor, WarehouseDatasetVersion $input, TabularPreparationRevision $revision, bool $preview = false): void
    {
        $this->authorizeInput($actor, $input);
        abort_unless($revision->country_code === $actor->country_code && $revision->warehouse_dataset_series_id === $input->edition->warehouse_dataset_series_id, 403);
        $this->referenceVersions($actor, $revision);
        if ($revision->status !== 'AVAILABLE') {
            abort_unless($preview && $revision->status === 'DRAFT', 403);
            $this->authorizeManager($actor);
        }
        if ($revision->schema_version !== 1 || ! hash_equals($revision->content_hash, hash('sha256', json_encode($revision->configuration, JSON_THROW_ON_ERROR)))) {
            throw ValidationException::withMessages(['revision' => 'This revision is unsupported or its content hash differs. Ask a manager for a new revision.']);
        }
        $allowedSettings = ['name', 'target_series', 'description', 'grain', 'parser', 'expected_headers', 'expected_width',
            'headerless_acknowledged', 'coverage', 'requires_review', 'unique_key', 'exclude_blank_rows', 'exclusions', 'fields',
            'source_metadata', 'source_coverage', 'copied_from_revision_id', 'compatibility_baseline_id',
            'compatibility_reason', 'compatibility_acknowledged', 'compatibility_baseline_hash'];
        if (array_diff(array_keys($revision->configuration), $allowedSettings) !== []) {
            throw ValidationException::withMessages(['revision' => 'This revision uses unsupported preparation settings. Ask a manager for a new revision.']);
        }
        $parser = $revision->configuration['parser'] ?? [];
        if (! is_array($parser) || array_diff(array_keys($parser), ['format', 'encoding', 'delimiter', 'header_record']) !== []
            || ($parser['format'] ?? null) !== 'CSV'
            || ! in_array($parser['delimiter'] ?? null, [',', ';', "\t", '|'], true)
            || ! in_array($parser['encoding'] ?? null, ['UTF-8', 'UTF-16LE', 'UTF-16BE', 'Windows-1252', 'ISO-8859-1'], true)
            || ! array_key_exists('header_record', $parser)
            || ($parser['header_record'] !== null && (! is_int($parser['header_record']) || $parser['header_record'] < 1))) {
            throw ValidationException::withMessages(['revision' => 'This revision uses unsupported parser settings. Ask a manager for a new revision.']);
        }
        $allowedFieldSettings = ['position', 'name', 'meaning', 'required', 'type', 'trim', 'missing_tokens', 'decimal_separator',
            'group_separator', 'precision', 'scale', 'true_tokens', 'false_tokens', 'date_format', 'unit'];
        foreach ($revision->configuration['fields'] ?? [] as $field) {
            if (! is_array($field) || array_diff(array_keys($field), $allowedFieldSettings) !== []
                || ! in_array($field['type'] ?? 'text', ['text', 'integer', 'decimal', 'boolean', 'date'], true)
                || (($field['type'] ?? 'text') === 'date' && ! in_array($field['date_format'] ?? null, ['Y-m-d', 'd/m/Y', 'm/d/Y', 'd.m.Y', 'Y/m/d', 'Ymd'], true))) {
                throw ValidationException::withMessages(['revision' => 'This revision uses unsupported field settings. Ask a manager for a new revision.']);
            }
            $type = $field['type'] ?? 'text';
            if ((in_array($type, ['integer', 'decimal'], true) && ! in_array($field['group_separator'] ?? null, ['', '.', ',', ' '], true))
                || ($type === 'decimal' && (! in_array($field['decimal_separator'] ?? null, ['.', ','], true)
                    || $field['decimal_separator'] === ($field['group_separator'] ?? null)
                    || filter_var($field['precision'] ?? null, FILTER_VALIDATE_INT) === false || filter_var($field['scale'] ?? null, FILTER_VALIDATE_INT) === false
                    || $field['precision'] < 1 || $field['precision'] > 1000 || $field['scale'] < 0 || $field['scale'] > $field['precision']))
                || ($type === 'boolean' && (! is_array($field['true_tokens'] ?? null) || ! is_array($field['false_tokens'] ?? null)
                    || $field['true_tokens'] === [] || $field['false_tokens'] === []
                    || ! is_array($field['missing_tokens'] ?? [])
                    || array_intersect($field['true_tokens'], $field['false_tokens']) !== []
                    || array_intersect([...$field['true_tokens'], ...$field['false_tokens']], $field['missing_tokens'] ?? []) !== []))) {
                throw ValidationException::withMessages(['revision' => 'This revision uses unsupported field settings. Ask a manager for a new revision.']);
            }
        }
        if (($input->getAttribute('pipeline_manifest')['field_descriptions'] ?? []) !== $revision->configuration['source_metadata']
            || $input->edition->coverage !== $revision->configuration['source_coverage']) {
            throw ValidationException::withMessages(['input' => 'Source meanings, units or coverage changed. Ask a manager for a new revision.']);
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, int>  $limits
     * @return array<string, mixed>
     */
    private function prepare(WarehouseDatasetVersion $input, array $settings, array $limits, bool $preview, callable $checkpoint): array
    {
        $started = microtime(true);
        $limits['findings'] = min(1000, max(0, $limits['findings']));
        $startedMemory = memory_get_usage(false);
        $guard = static function () use ($started, $startedMemory, $limits, $checkpoint): void {
            $checkpoint();
            if (microtime(true) - $started >= $limits['seconds']) {
                throw new \RuntimeException('deadline: Execution deadline exceeded.');
            }
            if (memory_get_usage(false) - $startedMemory >= $limits['memory_bytes']) {
                throw new \RuntimeException('memory_limit: Worker memory limit exceeded.');
            }
        };
        $result = ['sample_only' => $preview, 'scan_complete' => false, 'bound_reached' => false, 'scanned' => 0, 'included' => 0,
            'rows' => [], 'findings' => [], 'issue_counts' => [], 'findings_truncated' => false,
            'source_columns' => [], 'excluded_columns' => [], 'excluded_records' => [], 'rule_counts' => [],
            'field_mappings' => $settings['fields'], 'rules' => $settings,
            'structural_assurance' => $settings['parser']['header_record'] === null ? 'HEADERLESS_ACKNOWLEDGED' : 'EXPECTED_HEADERS',
            'metadata_assurance' => $this->metadataAssurance($settings)];
        $source = null;
        $stream = null;
        foreach ($settings['fields'] as $field) {
            foreach (['trim', 'type', 'missing', 'required'] as $rule) {
                $result['rule_counts']['fields.'.$field['name'].'.'.$rule] = 0;
            }
        }
        foreach ($settings['exclusions'] ?? [] as $index => $exclusion) {
            $result['rule_counts']['exclusions.'.$index] = 0;
        }
        if (($settings['unique_key'] ?? []) !== []) {
            $result['rule_counts']['unique_key'] = 0;
        }
        try {
            if (count($settings['fields']) > $limits['selected_columns']) {
                throw new \RuntimeException('selected_column_limit: Too many selected columns.');
            }
            $source = Storage::disk($input->storageDisk())->readStream($input->file_path);
            $stream = fopen('php://temp/maxmemory:1048576', 'w+b');
            if (! is_resource($source) || ! is_resource($stream)) {
                throw new \RuntimeException('missing_input: The original is unavailable.');
            }
            $hash = hash_init('sha256');
            $size = 0;
            while (! feof($source)) {
                $guard();
                $chunk = fread($source, 8192);
                if ($chunk === false || ($chunk === '' && ! feof($source))) {
                    throw new \RuntimeException('read_failed: The original could not be read.');
                }
                $size += strlen($chunk);
                if ($size > $limits['bytes']) {
                    throw new \RuntimeException('byte_limit: The original exceeds the file byte limit.');
                }
                hash_update($hash, $chunk);
                if (fwrite($stream, $chunk) !== strlen($chunk)) {
                    throw new \RuntimeException('read_failed: Unable to stage the original for bounded parsing.');
                }
            }
            if (! hash_equals($input->checksum, hash_final($hash))) {
                throw new \RuntimeException('checksum: Original checksum differs from the pinned version.');
            }
            rewind($stream);
            $header = null;
            $seenKeys = [];
            $headerRecord = $settings['parser']['header_record'];
            $width = $settings['expected_width'] ?? count($settings['expected_headers']);
            if ($headerRecord === null) {
                $result['source_columns'] = array_map(fn (int $position): array => ['position' => $position, 'label' => null], range(1, $width));
            }
            foreach ($this->reader->strictCsv($stream, $limits, $guard, $settings['parser']['delimiter'], $settings['parser']['encoding']) as $record) {
                $guard();
                if ($preview && $result['scanned'] >= 1000) {
                    $result['bound_reached'] = true;
                    break;
                }
                if ($result['scanned'] >= $limits['records']) {
                    throw new \RuntimeException('record_limit: The source exceeds the scanned-record limit.');
                }
                $result['scanned']++;
                $reasons = [];
                foreach ($settings['exclusions'] ?? [] as $index => $exclusion) {
                    if ($record['record'] >= $exclusion['from'] && $record['record'] <= $exclusion['to']) {
                        $reasons[] = ['rule' => 'exclusions.'.$index, 'reason' => $exclusion['reason']];
                    }
                }
                if (($settings['exclude_blank_rows'] ?? false) && count(array_filter($record['values'], fn ($value) => $value !== '')) === 0) {
                    $reasons[] = ['rule' => 'exclude_blank_rows', 'reason' => 'blank'];
                }
                if ($headerRecord !== null && $record['record'] <= $headerRecord) {
                    $reasons[] = ['reason' => $record['record'] === $headerRecord ? 'header' : 'before_header', 'rule' => 'parser.header_record'];
                    $result['excluded_records'][] = ['record' => $record['record'], 'offset' => $record['offset'], 'line' => $record['line'],
                        'reason' => $record['record'] === $headerRecord ? 'header' : 'before_header', 'rule' => 'parser.header_record', 'reasons' => $reasons];
                    foreach ($reasons as $reason) {
                        $result['rule_counts'][$reason['rule']] = ($result['rule_counts'][$reason['rule']] ?? 0) + 1;
                    }
                    if ($record['record'] < $headerRecord) {
                        if ($preview && $result['scanned'] >= 1000) {
                            $result['bound_reached'] = true;
                            break;
                        }

                        continue;
                    }
                    $header = $record['values'];
                    if ($header !== $settings['expected_headers']) {
                        throw new \RuntimeException('headers: Source headers differ from the expected positional labels. Ask a manager for a new revision.');
                    }
                    foreach ($header as $index => $label) {
                        $result['source_columns'][] = ['position' => $index + 1, 'label' => $label];
                    }
                    if ($preview && $result['scanned'] >= 1000) {
                        $result['bound_reached'] = true;
                        break;
                    }

                    continue;
                }
                if ($reasons !== []) {
                    $result['excluded_records'][] = ['record' => $record['record'], 'offset' => $record['offset'], 'line' => $record['line'],
                        'reason' => $reasons[0]['reason'], 'rule' => $reasons[0]['rule'], 'reasons' => $reasons];
                    foreach ($reasons as $reason) {
                        $result['rule_counts'][$reason['rule']] = ($result['rule_counts'][$reason['rule']] ?? 0) + 1;
                    }
                    if ($preview && $result['scanned'] >= 1000) {
                        $result['bound_reached'] = true;
                        break;
                    }

                    continue;
                }
                if (count($record['values']) !== $width) {
                    throw new \RuntimeException('width: Record '.$record['record']." does not match the declared width of {$width}. Check the delimiter and source record.");
                }
                $data = [];
                $states = [];
                foreach ($settings['fields'] as $field) {
                    $value = $record['values'][$field['position'] - 1];
                    $converted = $this->values->convert($value, true, $field);
                    $result['rule_counts']['fields.'.$field['name'].'.type']++;
                    if ($field['required']) {
                        $result['rule_counts']['fields.'.$field['name'].'.required']++;
                    }
                    if (! in_array($converted['state'], ['present', 'invalid'], true)) {
                        $result['rule_counts']['fields.'.$field['name'].'.missing']++;
                    }
                    if ($converted['trimmed']) {
                        $rule = 'fields.'.$field['name'].'.trim';
                        $result['rule_counts'][$rule] = ($result['rule_counts'][$rule] ?? 0) + 1;
                    }
                    $data[$field['name']] = $converted['value'];
                    $states[$field['name']] = $converted['state'];
                    if ($converted['state'] === 'invalid' || ($field['required'] && $converted['value'] === null)) {
                        $code = $converted['state'] === 'invalid' ? 'invalid_type' : 'required';
                        $this->addFinding($result, $limits['findings'], ['code' => $code, 'severity' => 'blocking', 'rule' => 'fields.'.$field['name'].'.'.$code,
                            'record' => $record['record'], 'source_column' => $field['position'], 'output_column' => $field['name'],
                            'line' => $record['line'], 'offset' => $record['offset'], 'evidence' => mb_substr($value, 0, 200),
                            'state' => $converted['state'], 'message' => 'Supply a valid '.($field['type'] ?? 'text').' value using the declared format and tokens, or ask a manager for a new revision.']);
                    }
                }
                $result['rows'][] = ['data' => $data, 'source_states' => $states,
                    'lineage' => ['version_id' => $input->id, 'record' => $record['record'], 'offset' => $record['offset'], 'line' => $record['line']],
                    ...($preview ? ['source' => $record['values']] : [])];
                if (($settings['unique_key'] ?? []) !== []) {
                    $result['rule_counts']['unique_key']++;
                    $keyValues = array_map(fn (string $name) => $data[$name], $settings['unique_key']);
                    $key = json_encode($keyValues, JSON_THROW_ON_ERROR);
                    $code = in_array(null, $keyValues, true) ? 'missing_key' : (isset($seenKeys[$key]) ? 'duplicate_key' : null);
                    if ($code !== null) {
                        $this->addFinding($result, $limits['findings'], ['code' => $code, 'severity' => 'blocking', 'rule' => 'unique_key',
                            'record' => $record['record'], 'line' => $record['line'], 'offset' => $record['offset'],
                            'output_columns' => $settings['unique_key'], 'first_record' => $seenKeys[$key] ?? null,
                            'state' => $code === 'missing_key' ? 'missing' : 'duplicate',
                            'message' => 'Supply a complete unique key in the original and collect a correction. No records have been removed.']);
                    } else {
                        $seenKeys[$key] = $record['record'];
                    }
                }
                $result['included']++;
                if ($preview && ($result['included'] >= 100 || $result['scanned'] >= 1000)) {
                    $result['bound_reached'] = true;
                    break;
                }
            }
            if ($headerRecord !== null && $header === null && ! $result['bound_reached']) {
                throw new \RuntimeException('headers: The selected header record is missing. Select an existing single header record in a new revision.');
            }
            $result['scan_complete'] = ! $result['bound_reached'];
            if (! $preview && $result['included'] === 0) {
                $this->addFinding($result, $limits['findings'], ['code' => 'empty_output', 'severity' => 'blocking', 'rule' => 'nonempty',
                    'message' => 'The complete input produced no records. Check exclusions and collect data or request a new revision.']);
            }
        } catch (\RuntimeException $exception) {
            $result['scan_complete'] = false;
            [$code, $message] = array_pad(explode(': ', $exception->getMessage(), 2), 2, 'Preparation failed.');
            $this->addFinding($result, $limits['findings'], ['code' => $code, 'severity' => 'blocking', 'rule' => $code, 'message' => $message,
                ...($exception instanceof RawRecordException ? $exception->location
                    : (isset($record) && in_array($code, ['width', 'headers'], true) ? ['record' => $record['record'], 'line' => $record['line'], 'offset' => $record['offset']] : []))]);
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $selected = array_column($settings['fields'], 'position');
        $result['excluded_columns'] = array_values(array_filter($result['source_columns'], fn (array $column): bool => ! in_array($column['position'], $selected)));

        return $result;
    }

    /** @param array<string, mixed> $settings */
    private function metadataAssurance(array $settings): string
    {
        if ($settings['parser']['header_record'] === null) {
            return 'UNVERIFIED';
        }
        $headers = $settings['expected_headers'];
        $descriptions = $settings['source_metadata'];
        foreach ($settings['fields'] as $field) {
            $label = $headers[$field['position'] - 1] ?? '';
            if ($label === '' || count(array_keys($headers, $label, true)) !== 1) {
                return 'UNVERIFIED';
            }
            $matches = array_values(array_filter($descriptions, fn (array $description): bool => ($description['name'] ?? null) === $label));
            if (count($matches) !== 1 || ! is_string($matches[0]['meaning'] ?? null)
                || trim($matches[0]['meaning']) === '' || ! array_key_exists('unit', $matches[0])) {
                return 'UNVERIFIED';
            }
        }

        return 'VERIFIED';
    }

    /** @param array<string, mixed> $result @param array<string, mixed> $finding */
    private function addFinding(array &$result, int $limit, array $finding): void
    {
        $code = $finding['code'];
        $result['issue_counts'][$code] = ($result['issue_counts'][$code] ?? 0) + 1;
        if (count($result['findings']) < $limit) {
            $result['findings'][] = $finding;
        } else {
            $result['findings_truncated'] = true;
        }
    }

    /** @param array<string, mixed> $configuration */
    public function saveDraft(User $actor, int $versionId, array $configuration, ?TabularPreparationRevision $draft = null): TabularPreparationRevision
    {
        $this->authorizeManager($actor);
        $input = WarehouseDatasetVersion::findOrFail($versionId);
        $this->authorizeInput($actor, $input);
        $parser = is_array($configuration['parser'] ?? null) ? $configuration['parser'] : [];
        $headerless = array_key_exists('header_record', $parser) && $parser['header_record'] === null;
        $width = $headerless ? ($configuration['expected_width'] ?? 0) : count(is_array($configuration['expected_headers'] ?? null) ? $configuration['expected_headers'] : []);
        $settings = Validator::make($configuration, [
            'parser' => ['sometimes', 'array:format,encoding,delimiter,header_record'],
            'parser.format' => ['required_with:parser', 'in:CSV'],
            'parser.encoding' => ['required_with:parser', 'in:UTF-8,UTF-16LE,UTF-16BE,Windows-1252,ISO-8859-1'],
            'parser.delimiter' => ['present_with:parser', Rule::in([',', ';', "\t", '|'])],
            'parser.header_record' => ['present_with:parser', 'nullable', 'integer', 'min:1', 'max:10000'],
            'name' => ['required', 'string', 'max:255'],
            'target_series' => ['required', 'alpha_dash:ascii', 'lowercase', 'max:100'],
            'description' => ['required', 'string', 'max:2000'],
            'grain' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'expected_headers' => ['present', 'array', $headerless ? 'size:0' : 'min:1', 'max:1000'],
            'expected_headers.*' => ['present', 'nullable', 'string', 'max:65536'],
            'expected_width' => [$headerless ? 'required' : 'sometimes', 'integer', 'min:1', 'max:1000'],
            'headerless_acknowledged' => [$headerless ? 'accepted' : 'sometimes', 'boolean'],
            'coverage' => ['present', 'nullable', 'string', 'max:255'],
            'requires_review' => ['required', 'boolean'],
            'copied_from_revision_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'compatibility_baseline_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'compatibility_reason' => ['required_with:compatibility_baseline_id', 'nullable', 'string', 'max:2000'],
            'compatibility_acknowledged' => [Rule::when(! empty($configuration['compatibility_baseline_id']), ['required', 'accepted'], ['sometimes', 'boolean'])],
            'unique_key' => ['sometimes', 'array', 'max:100'],
            'unique_key.*' => ['required', 'string', 'distinct:strict'],
            'exclude_blank_rows' => ['sometimes', 'boolean'],
            'exclusions' => ['sometimes', 'array', 'max:1000'],
            'exclusions.*' => ['required', 'array:from,to,reason'],
            'exclusions.*.from' => ['required', 'integer', 'min:1', 'max:10000'],
            'exclusions.*.to' => ['required', 'integer', 'gte:exclusions.*.from', 'max:10000'],
            'exclusions.*.reason' => ['required', 'string', 'max:200'],
            'fields' => ['required', 'array', 'min:1', 'max:100'],
            'fields.*' => ['required', 'array:position,name,meaning,required,type,trim,missing_tokens,decimal_separator,group_separator,precision,scale,true_tokens,false_tokens,date_format,unit'],
            'fields.*.position' => ['required', 'integer', 'min:1', 'max:'.(is_numeric($width) ? $width : 0)],
            'fields.*.name' => ['required', 'regex:/^[a-zA-Z_][a-zA-Z0-9_]*$/D', 'max:100', 'distinct:strict'],
            'fields.*.meaning' => ['required', 'string', 'max:1000'],
            'fields.*.required' => ['required', 'boolean'],
            'fields.*.type' => ['sometimes', 'in:text,integer,decimal,boolean,date'],
            'fields.*.trim' => ['sometimes', 'boolean'],
            'fields.*.unit' => ['sometimes', 'nullable', 'string', 'max:100'],
            'fields.*.missing_tokens' => ['sometimes', 'array', 'max:100'],
            'fields.*.missing_tokens.*' => ['required', 'string', 'max:200'],
            'fields.*.group_separator' => ['sometimes', 'nullable', Rule::in(['', '.', ',', ' '])],
            'fields.*.decimal_separator' => ['required_if:fields.*.type,decimal', Rule::in(['.', ','])],
            'fields.*.precision' => ['required_if:fields.*.type,decimal', 'integer', 'min:1', 'max:1000'],
            'fields.*.scale' => ['required_if:fields.*.type,decimal', 'integer', 'min:0', 'max:1000'],
            'fields.*.true_tokens' => ['required_if:fields.*.type,boolean', 'array', 'min:1', 'max:100'],
            'fields.*.false_tokens' => ['required_if:fields.*.type,boolean', 'array', 'min:1', 'max:100'],
            'fields.*.true_tokens.*' => ['required', 'string', 'max:200'],
            'fields.*.false_tokens.*' => ['required', 'string', 'max:200'],
            'fields.*.date_format' => ['required_if:fields.*.type,date', Rule::in(['Y-m-d', 'd/m/Y', 'm/d/Y', 'd.m.Y', 'Y/m/d', 'Ymd'])],
        ])->validate();
        if (array_diff($settings['unique_key'] ?? [], array_column($settings['fields'], 'name')) !== []) {
            throw ValidationException::withMessages(['unique_key' => 'Select existing output field names for the key.']);
        }
        foreach ($settings['fields'] as $index => &$field) {
            if (in_array($field['type'] ?? 'text', ['integer', 'decimal'], true) && ! array_key_exists('group_separator', $field)) {
                throw ValidationException::withMessages(["fields.$index.group_separator" => 'Declare a grouping separator, or an empty string for none.']);
            }
            $field['group_separator'] = $field['group_separator'] ?? '';
            if (($field['type'] ?? 'text') === 'decimal'
                && ($field['scale'] > $field['precision'] || $field['decimal_separator'] === $field['group_separator'])) {
                throw ValidationException::withMessages(["fields.$index" => 'Use distinct separators and a scale no larger than precision.']);
            }
            if (($field['type'] ?? 'text') === 'boolean'
                && (array_intersect($field['true_tokens'], $field['false_tokens']) !== []
                    || array_intersect([...$field['true_tokens'], ...$field['false_tokens']], $field['missing_tokens'] ?? []) !== [])) {
                throw ValidationException::withMessages(["fields.$index" => 'True, false and missing tokens must not overlap.']);
            }
        }
        unset($field);
        $settings['parser'] ??= ['format' => 'CSV', 'encoding' => 'UTF-8', 'delimiter' => ',', 'header_record' => 1];
        if (! in_array($settings['parser']['delimiter'], [',', ';', "\t", '|'], true)) {
            throw ValidationException::withMessages(['parser.delimiter' => 'Select comma, semicolon, tab or pipe explicitly.']);
        }
        $settings['parser']['header_record'] = $headerless ? null : (int) $settings['parser']['header_record'];
        $settings['expected_headers'] = array_map(fn (?string $label): string => $label ?? '', $settings['expected_headers']);
        $settings['expected_width'] = (int) $width;
        $settings['headerless_acknowledged'] = $headerless;
        $settings['source_metadata'] = $input->getAttribute('pipeline_manifest')['field_descriptions'] ?? [];
        $settings['source_coverage'] = $input->edition->coverage;
        if (! empty($settings['copied_from_revision_id'])) {
            $settings['copied_from_revision_id'] = (int) $settings['copied_from_revision_id'];
            $origin = TabularPreparationRevision::findOrFail($settings['copied_from_revision_id']);
            $this->revision($actor, $origin);
            if ($origin->status !== 'AVAILABLE') {
                throw ValidationException::withMessages(['copied_from_revision_id' => 'Select an available revision to copy.']);
            }
        }
        if (! empty($settings['compatibility_baseline_id'])) {
            $baseline = app(ExchangeDatasetService::class)->detail($actor, ExchangeDataset::findOrFail($settings['compatibility_baseline_id']));
            if (($baseline->metadata['dataset_key'] ?? null) !== $settings['target_series']) {
                throw ValidationException::withMessages(['compatibility_baseline_id' => 'Select an authorized dataset in the declared target series.']);
            }
            $settings['compatibility_baseline_hash'] = hash('sha256', json_encode([
                'fields' => $baseline->metadata['fields'], 'grain' => $baseline->metadata['grain'] ?? null,
            ], JSON_THROW_ON_ERROR));
        }

        return DB::transaction(function () use ($actor, $input, $settings, $draft): TabularPreparationRevision {
            if ($draft !== null) {
                $this->reserveSqliteRevisionWrite($actor, $draft->id);
                $draft = TabularPreparationRevision::query()->lockForUpdate()->findOrFail($draft->id);
                abort_unless($draft->country_code === $actor->country_code && $draft->warehouse_dataset_series_id === $input->edition->warehouse_dataset_series_id, 403);
                $this->referenceVersions($actor, $draft);
                if ($draft->status !== 'DRAFT') {
                    throw ValidationException::withMessages(['revision' => 'Copy the available revision to a new draft before changing interpretation.']);
                }
                if (($draft->configuration['copied_from_revision_id'] ?? null) !== ($settings['copied_from_revision_id'] ?? null)) {
                    throw ValidationException::withMessages(['revision' => 'The origin of a saved draft cannot be changed.']);
                }
            }
            $attributes = [
                'country_code' => $actor->country_code, 'warehouse_dataset_series_id' => $input->edition->warehouse_dataset_series_id,
                'reference_version_id' => $input->id, 'created_by_user_id' => $actor->id,
                'name' => $settings['name'], 'status' => 'DRAFT', 'schema_version' => 1,
                'configuration' => $settings, 'content_hash' => hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR)),
            ];
            if ($draft === null) {
                return TabularPreparationRevision::create($attributes);
            }
            $draft->update($attributes);

            return $draft->refresh();
        }, attempts: 5);
    }

    public function makeAvailable(User $actor, TabularPreparationRevision $revision): TabularPreparationRevision
    {
        $this->authorizeManager($actor);

        return DB::transaction(function () use ($actor, $revision): TabularPreparationRevision {
            $this->reserveSqliteRevisionWrite($actor, $revision->id);
            $revision = TabularPreparationRevision::query()->lockForUpdate()->findOrFail($revision->id);
            abort_unless($revision->country_code === $actor->country_code, 403);
            $this->referenceVersions($actor, $revision);
            if ($revision->status === 'DRAFT') {
                $revision->update(['status' => 'AVAILABLE']);
            }

            return $revision->refresh();
        }, attempts: 5);
    }

    /** SQLite ignores FOR UPDATE, so reserve the writer before reading the draft. */
    private function reserveSqliteRevisionWrite(User $actor, int $revisionId): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::table((new TabularPreparationRevision)->getTable())
                ->where('country_code', $actor->country_code)->where('id', $revisionId)
                ->update(['id' => DB::raw('id')]);
        }
    }

    private function authorizeManager(User $actor): void
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code'), 403);
        Gate::forUser($actor)->authorize('manage:ingestion-pipelines');
    }

    private function authorizeInput(User $actor, WarehouseDatasetVersion $input, bool $disclosureOnly = false): void
    {
        abort_unless($actor->country_code === config('health_financing.instance.country_code') && $input->country_code === $actor->country_code, 403);
        if ($input->source_authorization_grant_id === null) {
            $this->lake->view($actor, $input);
        } else {
            if ($disclosureOnly) {
                $scope = $input->authorized_scope;
                if (! is_array($scope) || ! isset($scope['concept'], $scope['period'], $scope['geography'])) {
                    throw ValidationException::withMessages(['inputs' => 'The collected version has no recorded authorization scope.']);
                }
                $this->grants->authorize($actor, [
                    'grant_id' => $input->source_authorization_grant_id, 'concept' => $scope['concept'],
                    'period' => $scope['period'], 'geography' => $scope['geography'], 'operation' => 'access',
                ]);
            } else {
                $this->lake->authorizeProcessing($actor, $input);
            }
            $this->lake->authorizeResultDisclosure($actor, $input);
        }
        if ($input->format !== 'CSV') {
            throw ValidationException::withMessages(['input' => 'Select a CSV lake version and explicitly configure its interpretation.']);
        }
    }
}
