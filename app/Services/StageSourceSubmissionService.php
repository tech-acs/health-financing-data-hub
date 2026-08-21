<?php

namespace App\Services;

use App\Enums\SourceRowStatus;
use App\Enums\SourceSubmissionChannel;
use App\Enums\SourceSubmissionStatus;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceIngestionPipeline;
use App\Models\SourceRow;
use App\Models\SourceSubmission;
use App\Models\StagedSource;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StageSourceSubmissionService
{
    /**
     * @param  array<int, array<string, mixed>>  $records
     * @param  array<string, mixed>  $pipelineManifest
     */
    public function stage(SourceSubmission $submission, User $actor, array $records = [], ?SourceIngestionPipeline $pipeline = null, array $pipelineManifest = []): StagedSource
    {
        if ($submission->getRawOriginal('status') !== SourceSubmissionStatus::Staged->value) {
            throw ValidationException::withMessages(['submission' => 'Only valid staged submissions can become staged sources.']);
        }

        /** @var StagedSource|null $existing */
        $existing = $submission->stagedSource()->first();
        if ($existing !== null) {
            return $existing;
        }

        $grant = SourceAuthorizationGrant::query()->with('sourceOwner')->findOrFail($submission->source_authorization_grant_id);
        $disk = $submission->file_path !== null ? config('filesystems.default') : null;
        $byteSize = null;
        $detectedMime = null;
        $stagedPath = null;
        $payloadContent = $submission->payload_content;
        if ($submission->file_path !== null) {
            if (! Storage::disk($disk)->exists($submission->file_path)) {
                throw ValidationException::withMessages(['payload' => 'The preserved source payload is no longer available.']);
            }
            $byteSize = Storage::disk($disk)->size($submission->file_path);
            $detectedMime = Storage::disk($disk)->mimeType($submission->file_path);
            $stagedPath = 'staged-sources/'.Str::uuid().'/'.$submission->original_filename;
            Storage::disk($disk)->copy($submission->file_path, $stagedPath);
        } else {
            $byteSize = strlen((string) $payloadContent);
            $detectedMime = strtoupper((string) $submission->format) === 'JSON' ? 'application/json' : 'text/plain';
        }

        $channel = SourceSubmissionChannel::from((string) $submission->getRawOriginal('channel'))->value;
        $adapter = config("health_financing.ingestion.adapters.{$channel}", config('health_financing.ingestion.adapters.unknown'));
        try {
            return DB::transaction(function () use ($submission, $actor, $grant, $disk, $byteSize, $detectedMime, $adapter, $channel, $stagedPath, $payloadContent, $records, $pipeline, $pipelineManifest): StagedSource {
                $stagedSource = StagedSource::create([
                    'staged_source_id' => (string) Str::uuid(),
                    'data_source_id' => $submission->getAttribute('data_source_id'),
                    'source_submission_id' => $submission->id,
                    'source_authorization_grant_id' => $grant->id,
                    'source_owner_id' => $grant->source_owner_id,
                    'country_code' => $submission->country_code,
                    'checksum' => $submission->checksum,
                    'byte_size' => $byteSize,
                    'storage_disk' => $disk,
                    'file_path' => $stagedPath,
                    'payload_content' => $payloadContent,
                    'original_filename' => $submission->original_filename,
                    'detected_mime' => $detectedMime,
                    'channel' => $channel,
                    'schema_version' => config('health_financing.ingestion.schema_version'),
                    'adapter_name' => $adapter['name'],
                    'adapter_version' => $adapter['version'],
                    'parser_version' => config('health_financing.ingestion.parser_version'),
                    'validation_version' => config('health_financing.ingestion.validation_version'),
                    'code_list_version' => config('health_financing.ingestion.code_list_version'),
                    'cross_walk_version' => config('health_financing.ingestion.cross_walk_version'),
                    'transformation_version' => config('health_financing.ingestion.transformation_version'),
                    'source_ingestion_pipeline_id' => $pipeline?->id,
                    'source_ingestion_pipeline_version' => $pipeline?->version,
                    'staged_at' => now(),
                    'retention_terms' => $grant->retention_terms,
                    'retention_until' => null,
                    'authorization_snapshot' => [
                        'grant_id' => $grant->id,
                        'country_code' => $grant->country_code,
                        'concepts' => $grant->concepts,
                        'periods' => $grant->periods,
                        'geographies' => $grant->geographies,
                        'grains' => $grant->grains,
                        'operations' => $grant->operations,
                        'retention_terms' => $grant->retention_terms,
                        'reuse_terms' => $grant->reuse_terms,
                        'publication_terms' => $grant->publication_terms,
                        'revocation_contact' => $grant->revocation_contact,
                        'effective_from' => $this->formatDate($grant->getAttribute('effective_from')),
                        'effective_until' => $this->formatDate($grant->getAttribute('effective_until')),
                    ],
                    'payload_manifest' => [
                        'submission_id' => $submission->submission_id,
                        'checksum' => $submission->checksum,
                        'source_name' => $submission->source_name,
                        'source_system' => $submission->source_system,
                        'metadata' => $submission->raw_metadata,
                        'pipeline' => $pipelineManifest,
                    ],
                    'correction_of_submission_id' => $submission->corrects_submission_id,
                ]);

                foreach ($records as $record) {
                    SourceRow::create([
                        ...$record,
                        'source_row_id' => (string) Str::uuid(),
                        'staged_source_id' => $stagedSource->id,
                        'country_code' => $stagedSource->country_code,
                        'status' => SourceRowStatus::Unmapped,
                        'created_by_user_id' => $actor->id,
                    ]);
                }

                return $stagedSource;
            });
        } catch (\Throwable $exception) {
            if ($stagedPath !== null && $disk !== null) {
                Storage::disk($disk)->delete($stagedPath);
            }

            throw $exception;
        }
    }

    private function formatDate(mixed $value): ?string
    {
        return $value instanceof \DateTimeInterface ? $value->format(DATE_ATOM) : ($value !== null ? (string) $value : null);
    }
}
