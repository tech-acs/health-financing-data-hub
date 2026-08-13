<?php

namespace App\Services;

use App\Enums\SourceReplayStatus;
use App\Models\SourceReplay;
use App\Models\StagedSource;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SourceReplayService
{
    public function __construct(private readonly SourceAuthorizationGrantService $grantService) {}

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
                ]);
            }
        } catch (AuthorizationException $exception) {
            $status = SourceReplayStatus::Blocked;
            $blockedReason = $exception->getMessage();
        }

        if ($status === SourceReplayStatus::Pending) {
            $status = SourceReplayStatus::Running;
            if ($stagedSource->file_path !== null) {
                $disk = Storage::disk((string) $stagedSource->storage_disk);
                if (! $disk->exists($stagedSource->file_path)) {
                    $status = SourceReplayStatus::Failed;
                    $failureDetails = 'The staged payload is no longer available.';
                } else {
                    $outputChecksum = hash('sha256', (string) $disk->get($stagedSource->file_path));
                    if ($outputChecksum !== $stagedSource->checksum) {
                        $status = SourceReplayStatus::Failed;
                        $failureDetails = 'The staged payload checksum no longer matches its pinned identity.';
                        $outputChecksum = null;
                    }
                }
            } else {
                $outputChecksum = $stagedSource->checksum;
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
