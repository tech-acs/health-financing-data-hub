<?php

namespace App\Services;

use App\Enums\SourceReplayStatus;
use App\Models\SourceReplay;
use App\Models\SourceRow;
use App\Models\StagedSource;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SourceReplayService
{
    public function __construct(
        private readonly SourceAuthorizationGrantService $grantService,
        private readonly SourcePayloadParser $payloadParser,
    ) {}

    public function request(User $actor, StagedSource $stagedSource): SourceReplay
    {
        $status = SourceReplayStatus::Pending;
        $blockedReason = null;
        $failureDetails = null;
        $outputChecksum = null;
        $startedAt = now();
        $completedAt = null;
        /** @var array<string, mixed> $authorizationSnapshot */
        $authorizationSnapshot = is_array($stagedSource->getAttribute('authorization_snapshot')) ? $stagedSource->getAttribute('authorization_snapshot') : [];
        /** @var array<string, mixed> $payloadManifest */
        $payloadManifest = is_array($stagedSource->getAttribute('payload_manifest')) ? $stagedSource->getAttribute('payload_manifest') : [];
        $metadata = is_array($payloadManifest['metadata'] ?? null) ? $payloadManifest['metadata'] : [];
        $concepts = $metadata['concepts'] ?? [];

        try {
            foreach (is_array($concepts) ? $concepts : [] as $concept) {
                $this->grantService->authorizeForReplay($actor, [
                    'grant_id' => $stagedSource->source_authorization_grant_id,
                    'concept' => $concept,
                    'period' => (string) ($metadata['period'] ?? ''),
                    'geography' => (string) ($metadata['geography'] ?? ''),
                    'grain' => (string) ($metadata['grain'] ?? ''),
                ]);
            }
        } catch (AuthorizationException $exception) {
            $status = SourceReplayStatus::Blocked;
            $blockedReason = $exception->getMessage();
        }

        if ($status === SourceReplayStatus::Pending) {
            $status = SourceReplayStatus::Running;
            $payload = null;
            if ($stagedSource->file_path !== null) {
                $disk = Storage::disk((string) $stagedSource->storage_disk);
                if (! $disk->exists($stagedSource->file_path)) {
                    $status = SourceReplayStatus::Failed;
                    $failureDetails = 'The staged payload is no longer available.';
                } else {
                    $payload = (string) $disk->get($stagedSource->file_path);
                    $outputChecksum = hash('sha256', $payload);
                    if ($outputChecksum !== $stagedSource->checksum) {
                        $status = SourceReplayStatus::Failed;
                        $failureDetails = 'The staged payload checksum no longer matches its pinned identity.';
                        $outputChecksum = null;
                    }
                }
            } else {
                $payload = (string) $stagedSource->payload_content;
                $outputChecksum = hash('sha256', $payload);
                if ($outputChecksum !== $stagedSource->checksum) {
                    $status = SourceReplayStatus::Failed;
                    $failureDetails = 'The staged payload checksum no longer matches its pinned identity.';
                    $outputChecksum = null;
                }
            }

            if ($status === SourceReplayStatus::Running && $stagedSource->parser_version !== config('health_financing.ingestion.parser_version')) {
                $status = SourceReplayStatus::Failed;
                $failureDetails = 'The pinned parser version is not available in this environment.';
                $outputChecksum = null;
            }

            if ($status === SourceReplayStatus::Running && $payload !== null) {
                try {
                    $replayedRecords = $this->payloadParser->parse($payload, (string) ($metadata['format'] ?? ''), $metadata);
                    $expectedRows = collect($replayedRecords)->map(fn (array $record): array => [
                        'concept' => $record['concept'],
                        'payload_locator' => $record['payload_locator'],
                        'raw_payload' => $record['raw_payload'],
                    ])->values()->all();
                    $preservedRows = $stagedSource->rows()->oldest('id')->get()->map(function (SourceRow $row): array {
                        $rawPayload = $row->getAttribute('raw_payload');

                        return [
                            'concept' => $row->concept,
                            'payload_locator' => $row->payload_locator,
                            'raw_payload' => is_array($rawPayload) ? $rawPayload : [],
                        ];
                    })->values()->all();

                    if ($expectedRows !== $preservedRows) {
                        $status = SourceReplayStatus::Failed;
                        $failureDetails = 'The pinned parser no longer reproduces the preserved source rows.';
                        $outputChecksum = null;
                    }
                } catch (ValidationException $exception) {
                    $status = SourceReplayStatus::Failed;
                    $failureDetails = collect($exception->errors())->flatten()->implode(' ');
                    $outputChecksum = null;
                }
            }

            if ($status === SourceReplayStatus::Running) {
                $status = SourceReplayStatus::Completed;
                $completedAt = now();
            }
        }

        return DB::transaction(function () use ($actor, $stagedSource, $status, $blockedReason, $failureDetails, $outputChecksum, $startedAt, $completedAt, $authorizationSnapshot): SourceReplay {
            return SourceReplay::create([
                'replay_id' => (string) Str::uuid(),
                'staged_source_id' => $stagedSource->id,
                'requested_by_user_id' => $actor->id,
                'status' => $status,
                'version_bundle' => [
                    'schema_version' => $stagedSource->schema_version,
                    'adapter_name' => $stagedSource->adapter_name,
                    'adapter_version' => $stagedSource->adapter_version,
                    'parser_version' => $stagedSource->parser_version,
                    'validation_version' => $stagedSource->validation_version,
                    'code_list_version' => $stagedSource->code_list_version,
                    'cross_walk_version' => $stagedSource->cross_walk_version,
                    'transformation_version' => $stagedSource->transformation_version,
                    'pipeline_id' => $stagedSource->source_ingestion_pipeline_id,
                    'pipeline_version' => $stagedSource->source_ingestion_pipeline_version,
                ],
                'authorization_snapshot' => $authorizationSnapshot,
                'input_checksum' => $stagedSource->checksum,
                'output_checksum' => $outputChecksum,
                'blocked_reason' => $blockedReason,
                'failure_details' => $failureDetails,
                'started_at' => $status === SourceReplayStatus::Blocked ? null : $startedAt,
                'completed_at' => $completedAt,
            ]);
        });
    }
}
