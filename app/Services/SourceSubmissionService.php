<?php

namespace App\Services;

use App\Enums\SourceSubmissionChannel;
use App\Enums\SourceSubmissionStatus;
use App\Models\SourceSubmission;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class SourceSubmissionService
{
    public function __construct(
        private readonly SourceAuthorizationGrantService $grantService,
        private readonly StageSourceSubmissionService $stagingService,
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
        $validated = Validator::make($attributes, [
            'channel' => ['required', 'string'],
            'grant_id' => ['nullable', 'integer'],
            'publisher' => ['required', 'string', 'max:255'],
            'source_name' => ['required', 'string', 'max:255'],
            'source_system' => ['required', 'string', 'max:255'],
            'concepts' => ['required', 'array', 'min:1'],
            'concepts.*' => ['string', 'max:255'],
            'period' => ['required', 'string', 'max:50'],
            'period_type' => ['required', 'string', 'max:50'],
            'geography' => ['required', 'string', 'max:100'],
            'grain' => ['required', 'string', 'max:100'],
            'format' => ['required', 'string', 'max:100'],
            'units' => ['required', 'string', 'max:100'],
            'currency_basis' => ['required', 'string', 'max:100'],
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
        $this->validatePayload($channel, $file, $attributes, $findings);

        $grant = null;
        if (is_numeric($attributes['grant_id'] ?? null)) {
            foreach ((array) ($attributes['concepts'] ?? []) as $concept) {
                try {
                    $authorizedGrant = $this->grantService->authorizeForStaging($actor, [
                        'grant_id' => (int) $attributes['grant_id'],
                        'concept' => (string) $concept,
                        'period' => (string) ($attributes['period'] ?? ''),
                        'geography' => (string) ($attributes['geography'] ?? ''),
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

        $correction = $this->correction($actor, $attributes['corrects_submission_id'] ?? null, $findings);
        $storedPath = $file !== null ? $file->store('source-submissions', config('filesystems.default')) : null;
        $checksum = $this->checksum($file, $attributes);
        $duplicate = $this->duplicate($checksum, $attributes['provenance_uri'] ?? null, $correction?->id, $findings);
        $status = $findings === [] ? SourceSubmissionStatus::Staged : SourceSubmissionStatus::Quarantined;

        try {
            $submission = DB::transaction(function () use ($actor, $attributes, $channel, $grant, $correction, $storedPath, $checksum, $duplicate, $findings, $status, $file): SourceSubmission {
                $submission = SourceSubmission::create([
                    'submission_id' => (string) Str::uuid(),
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
                    'original_filename' => $file?->getClientOriginalName(),
                    'checksum' => $checksum,
                    'findings' => $findings,
                    'raw_metadata' => $attributes,
                    'corrects_submission_id' => $correction?->id,
                    'duplicate_of_id' => $duplicate?->id,
                ]);

                if ($status === SourceSubmissionStatus::Staged) {
                    $this->stagingService->stage($submission, $actor);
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
    private function validatePayload(SourceSubmissionChannel $channel, ?UploadedFile $file, array $attributes, array &$findings): void
    {
        if ($channel === SourceSubmissionChannel::File && $file === null) {
            $this->addFinding($findings, 'payload_missing', 'file', 'A source file is required for file submissions.');

            return;
        }

        if ($channel !== SourceSubmissionChannel::File && $file !== null) {
            $this->addFinding($findings, 'payload_not_allowed', 'file', 'Files are only accepted for file submissions.');
        }

        if ($channel === SourceSubmissionChannel::ExternalReference && ! filled($attributes['external_reference'] ?? null)) {
            $this->addFinding($findings, 'reference_missing', 'external_reference', 'A labelled external reference is required.');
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

        if (strtoupper((string) ($attributes['format'] ?? '')) === 'JSON') {
            $contents = file_get_contents($file->getRealPath());
            json_decode((string) $contents, true);
            if ($contents === false || json_last_error() !== JSON_ERROR_NONE) {
                $this->addFinding($findings, 'payload_unreadable', 'file', 'The JSON payload could not be parsed.');
            }
        }
    }

    /**
     * @param  array<int, array{code: string, field: string, message: string, severity: string}>  $findings
     */
    private function addFinding(array &$findings, string $code, string $field, string $message): void
    {
        $findings[] = ['code' => $code, 'field' => $field, 'message' => $message, 'severity' => 'error'];
    }

    private function checksum(?UploadedFile $file, array $attributes): string
    {
        if ($file !== null && is_file($file->getRealPath())) {
            return hash_file('sha256', $file->getRealPath()) ?: hash('sha256', $file->getClientOriginalName());
        }

        return hash('sha256', serialize($attributes));
    }

    private function duplicate(string $checksum, mixed $provenanceUri, ?int $correctionId, array &$findings): ?SourceSubmission
    {
        if (! filled($provenanceUri)) {
            return null;
        }

        $duplicate = SourceSubmission::query()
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
