<?php

namespace App\Services;

use App\Enums\CurrencyBasis;
use App\Enums\SourceFormat;
use App\Enums\SourcePeriodType;
use App\Enums\SourceSubmissionChannel;
use App\Enums\SourceSubmissionStatus;
use App\Models\DataSource;
use App\Models\SourceOwner;
use App\Models\SourceSubmission;
use App\Models\User;
use App\Services\SourceIngestionPipelines\IngestionPipelineContext;
use App\Services\SourceIngestionPipelines\SourceIngestionPipelineRunner;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class SourceSubmissionService
{
    public function __construct(
        private readonly SourceAuthorizationGrantService $grantService,
        private readonly StageSourceSubmissionService $stagingService,
        private readonly SourceIngestionPipelineRunner $pipelineRunner,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $actor, array $attributes, ?UploadedFile $file = null): SourceSubmission
    {
        Gate::forUser($actor)->authorize('create', SourceSubmission::class);

        $findings = [];
        $channel = SourceSubmissionChannel::tryFrom((string) ($attributes['channel'] ?? '')) ?? SourceSubmissionChannel::Unknown;
        $countryCode = (string) ($attributes['country_code'] ?? config('health_financing.instance.country_code'));
        $payload = $this->payload($file, $attributes);
        $metadata = Arr::except($attributes, ['payload']);
        $validated = Validator::make($attributes, [
            'channel' => ['required', Rule::enum(SourceSubmissionChannel::class)],
            'grant_id' => ['nullable', 'integer'],
            'publisher' => ['nullable', 'string', 'max:255'],
            'source_name' => ['required', 'string', 'max:255'],
            'source_system' => ['required', 'string', 'max:255'],
            'concepts' => ['required', 'array', 'min:1'],
            'concepts.*' => ['string', 'max:255'],
            'period' => ['required', 'string', 'max:50'],
            'period_type' => ['required', Rule::enum(SourcePeriodType::class)],
            'geography' => ['required', 'string', 'max:100'],
            'grain' => ['required', 'string', 'max:100'],
            'format' => ['required', Rule::enum(SourceFormat::class)],
            'units' => ['required', 'string', 'max:100'],
            'currency_basis' => ['required', Rule::enum(CurrencyBasis::class)],
            'vintage' => ['required', 'string', 'max:100'],
            'extracted_at' => ['required', 'date'],
            'contact' => ['required', 'string', 'max:255'],
            'provenance_uri' => ['required', 'url', 'max:2048'],
            'external_reference' => ['nullable', 'url', 'max:2048'],
            'corrects_submission_id' => ['nullable', 'integer'],
        ])->errors()->toArray();

        foreach ($validated as $field => $messages) {
            foreach ($messages as $message) {
                $this->addFinding($findings, str_ends_with($message, 'field is required.') ? 'missing_metadata' : 'invalid_metadata', $field, $message);
            }
        }

        if ($channel === SourceSubmissionChannel::Unknown) {
            $this->addFinding($findings, 'invalid_channel', 'channel', 'The submission channel is not supported.');
        }

        if ($countryCode !== config('health_financing.instance.country_code')) {
            $this->addFinding($findings, 'invalid_country', 'country_code', 'The submission country must be Ethiopia.');
        }

        $this->validateControlledValues($attributes, $findings);
        $this->validatePayload($channel, $file, $payload, $attributes, $findings);

        $grant = null;
        $dataSource = null;
        $pipeline = null;
        if (is_numeric($attributes['grant_id'] ?? null)) {
            foreach ((array) ($attributes['concepts'] ?? []) as $concept) {
                try {
                    $authorizedGrant = $this->grantService->authorizeForStaging($actor, [
                        'grant_id' => (int) $attributes['grant_id'],
                        'concept' => (string) $concept,
                        'period' => (string) ($attributes['period'] ?? ''),
                        'geography' => (string) ($attributes['geography'] ?? ''),
                        'grain' => (string) ($attributes['grain'] ?? ''),
                    ]);
                    $grant ??= $authorizedGrant;
                } catch (AuthorizationException|ValidationException $exception) {
                    $this->addFinding($findings, 'authorization_failed', 'grant_id', $exception->getMessage());
                    break;
                }
            }
        } else {
            $this->addFinding($findings, 'authorization_missing', 'grant_id', 'An active source authorization grant is required.');
        }

        if ($grant !== null) {
            $publisher = SourceOwner::query()->whereKey($grant->source_owner_id)->value('name');
            $attributes['publisher'] = $publisher ?? $attributes['publisher'] ?? null;
            $metadata['publisher'] = $attributes['publisher'];
            $dataSource = DataSource::query()->firstOrCreate(
                [
                    'source_owner_id' => $grant->source_owner_id,
                    'country_code' => $countryCode,
                    'code' => strtoupper(trim((string) ($attributes['source_system'] ?? ''))),
                ],
                [
                    'data_source_id' => (string) Str::uuid(),
                    'name' => (string) ($attributes['source_system'] ?? 'Source system'),
                    'type' => 'operational_system',
                    'status' => 'ACTIVE',
                ],
            );
            if ($grant->getAttribute('data_source_id') !== null && $grant->getAttribute('data_source_id') !== $dataSource->getKey()) {
                $this->addFinding($findings, 'source_mismatch', 'source_system', 'The submitted data source does not match the authorization grant.');
                $dataSource = $grant->dataSource;
            }
            $grant->load('activeIngestionPipeline.steps');
            $pipeline = $grant->activeIngestionPipeline;
            if ($pipeline === null) {
                $this->addFinding($findings, 'pipeline_missing', 'grant_id', 'The source authorization grant has no active ingestion pipeline.');
            }
        }

        $parsedRows = [];
        $pipelineManifest = [];
        if ($findings === [] && $pipeline !== null) {
            try {
                $pipelineContext = $this->pipelineRunner->run($pipeline, new IngestionPipelineContext(
                    actor: $actor,
                    payload: $payload,
                    metadata: $metadata,
                ));
                $parsedRows = $pipelineContext->records;
                $pipelineManifest = $pipelineContext->manifest;
            } catch (ValidationException $exception) {
                foreach ($exception->errors() as $messages) {
                    foreach ($messages as $message) {
                        $this->addFinding($findings, 'payload_schema_invalid', 'payload', $message);
                    }
                }
            }
        }

        $correction = $this->correction($actor, $attributes['corrects_submission_id'] ?? null, $findings);
        $storedPath = $file !== null ? $file->store('source-submissions', config('filesystems.default')) : null;
        $checksum = hash('sha256', $payload);
        $duplicate = $this->duplicate($checksum, $attributes['provenance_uri'] ?? null, $correction?->id, $findings);
        $status = $findings === [] ? SourceSubmissionStatus::Staged : SourceSubmissionStatus::Quarantined;

        try {
            $submission = DB::transaction(function () use ($actor, $attributes, $metadata, $channel, $grant, $dataSource, $pipeline, $pipelineManifest, $correction, $storedPath, $payload, $checksum, $duplicate, $findings, $status, $file, $parsedRows): SourceSubmission {
                $submission = SourceSubmission::create([
                    'submission_id' => (string) Str::uuid(),
                    'data_source_id' => $dataSource?->getKey(),
                    'source_authorization_grant_id' => $grant?->id,
                    'source_owner_id' => $grant?->source_owner_id,
                    'submitted_by_user_id' => $actor->id,
                    'country_code' => config('health_financing.instance.country_code'),
                    'channel' => $channel,
                    'status' => $status,
                    'publisher' => $attributes['publisher'] ?? null,
                    'source_name' => $attributes['source_name'] ?? null,
                    'source_system' => $attributes['source_system'] ?? null,
                    'concepts' => $attributes['concepts'] ?? null,
                    'period' => $attributes['period'] ?? null,
                    'period_type' => $attributes['period_type'] ?? null,
                    'geography' => $attributes['geography'] ?? null,
                    'grain' => $attributes['grain'] ?? null,
                    'format' => $attributes['format'] ?? null,
                    'units' => $attributes['units'] ?? null,
                    'currency_basis' => $attributes['currency_basis'] ?? null,
                    'vintage' => $attributes['vintage'] ?? null,
                    'extracted_at' => $this->dateOrNull($attributes['extracted_at'] ?? null),
                    'submitted_at' => now(),
                    'contact' => $attributes['contact'] ?? null,
                    'provenance_uri' => $attributes['provenance_uri'] ?? null,
                    'external_reference' => $attributes['external_reference'] ?? null,
                    'file_path' => $storedPath,
                    'payload_content' => $file === null ? $payload : null,
                    'original_filename' => $file?->getClientOriginalName(),
                    'checksum' => $checksum,
                    'findings' => $findings,
                    'raw_metadata' => $metadata,
                    'corrects_submission_id' => $correction?->id,
                    'duplicate_of_id' => $duplicate?->id,
                ]);

                if ($status === SourceSubmissionStatus::Staged) {
                    $this->stagingService->stage($submission, $actor, $parsedRows, $pipeline, $pipelineManifest);
                }

                return $submission;
            });

            return $submission;
        } catch (Throwable $exception) {
            if ($storedPath !== null) {
                Storage::delete($storedPath);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<int, array{code: string, field: string, message: string, severity: string}>  $findings
     * @param  array<string, mixed>  $attributes
     */
    private function validateControlledValues(array $attributes, array &$findings): void
    {
        $period = (string) ($attributes['period'] ?? '');
        if ($period !== '' && ! preg_match('/^\d{4}(?:[\/-]\d{2,4})?$/', $period)) {
            $this->addFinding($findings, 'invalid_period', 'period', 'The reporting period must use a supported year or year-range format.');
        }

        foreach ([
            'period_type' => 'period_types',
            'format' => 'formats',
            'units' => 'units',
            'currency_basis' => 'currency_bases',
        ] as $field => $configKey) {
            $value = $field === 'format' ? strtoupper((string) ($attributes[$field] ?? '')) : ($attributes[$field] ?? '');
            if ($value !== '' && ! in_array($value, config("health_financing.source_submission.{$configKey}"), true)) {
                $this->addFinding($findings, "invalid_{$field}", $field, "The {$field} value is not supported for this instance.");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array{code: string, field: string, message: string, severity: string}>  $findings
     */
    private function validatePayload(SourceSubmissionChannel $channel, ?UploadedFile $file, string $payload, array $attributes, array &$findings): void
    {
        if ($channel === SourceSubmissionChannel::File && $file === null) {
            $this->addFinding($findings, 'payload_missing', 'file', 'A source file is required for file submissions.');

            return;
        }

        if ($channel === SourceSubmissionChannel::File && $payload === '') {
            $this->addFinding($findings, 'payload_unreadable', 'file', 'The uploaded payload is unreadable or empty.');
        }

        if ($channel !== SourceSubmissionChannel::File && $file !== null) {
            $this->addFinding($findings, 'payload_not_allowed', 'file', 'Files are only accepted for file submissions.');
        }

        if ($channel !== SourceSubmissionChannel::File && $payload === '') {
            $this->addFinding($findings, 'payload_missing', 'payload', 'The original source payload is required for this submission channel.');
        }

        if ($channel === SourceSubmissionChannel::ExternalReference && ! filled($attributes['external_reference'] ?? null)) {
            $this->addFinding($findings, 'reference_missing', 'external_reference', 'A labelled external reference is required.');
        }

        if ($payload === '' && $file === null) {
            return;
        }

        if (strlen($payload) > 102400 * 1024) {
            $this->addFinding($findings, 'payload_too_large', 'payload', 'The source payload exceeds the 100 MB intake limit.');
        }

        if ($file === null) {
            return;
        }

        if (! is_file($file->getRealPath()) || $file->getSize() === 0) {
            $this->addFinding($findings, 'payload_unreadable', 'file', 'The uploaded payload is unreadable or empty.');

            return;
        }

        if ($file->getSize() > 102400 * 1024) {
            $this->addFinding($findings, 'payload_too_large', 'file', 'The uploaded payload exceeds the 100 MB intake limit.');
        }

        $allowedMimeTypes = [
            'text/plain', 'text/csv', 'application/json', 'application/pdf',
            'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/octet-stream',
        ];
        if (! in_array($file->getMimeType(), $allowedMimeTypes, true)) {
            $this->addFinding($findings, 'payload_type_unsupported', 'file', 'The uploaded payload type is not supported.');
        }

    }

    /**
     * @param  array<int, array{code: string, field: string, message: string, severity: string}>  $findings
     */
    private function addFinding(array &$findings, string $code, string $field, string $message): void
    {
        $findings[] = ['code' => $code, 'field' => $field, 'message' => $message, 'severity' => 'error'];
    }

    /** @param array<string, mixed> $attributes */
    private function payload(?UploadedFile $file, array $attributes): string
    {
        if ($file !== null && is_file($file->getRealPath())) {
            $contents = file_get_contents($file->getRealPath());

            return $contents === false ? '' : $contents;
        }

        return is_string($attributes['payload'] ?? null) ? $attributes['payload'] : '';
    }

    private function duplicate(string $checksum, mixed $provenanceUri, ?int $correctionId, array &$findings): ?SourceSubmission
    {
        if (! filled($provenanceUri)) {
            return null;
        }

        $duplicate = SourceSubmission::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('checksum', $checksum)
            ->where('provenance_uri', $provenanceUri)
            ->when($correctionId !== null, fn ($query) => $query->where('id', '<>', $correctionId))
            ->latest('id')
            ->first();

        if ($duplicate !== null) {
            $this->addFinding($findings, 'duplicate_identity', 'checksum', 'This payload and provenance already exist as a submission.');
        }

        return $duplicate;
    }

    private function correction(User $actor, mixed $submissionId, array &$findings): ?SourceSubmission
    {
        if (! filled($submissionId)) {
            return null;
        }

        $submission = SourceSubmission::query()
            ->whereKey($submissionId)
            ->whereBelongsTo($actor, 'submitter')
            ->first();

        if ($submission === null || $submission->getRawOriginal('status') !== SourceSubmissionStatus::Quarantined->value) {
            $this->addFinding($findings, 'invalid_correction', 'corrects_submission_id', 'A correction must reference one of your quarantined submissions.');

            return null;
        }

        return $submission;
    }

    private function dateOrNull(mixed $value): mixed
    {
        return is_string($value) && strtotime($value) !== false ? $value : null;
    }
}
