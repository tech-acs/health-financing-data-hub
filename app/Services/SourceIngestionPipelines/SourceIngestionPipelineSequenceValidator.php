<?php

namespace App\Services\SourceIngestionPipelines;

use App\Enums\SourceIngestionAdapterStage;
use App\Enums\SourceIngestionArtifactType;
use App\Models\SourceIngestionPipelineStep;
use Illuminate\Validation\ValidationException;

final class SourceIngestionPipelineSequenceValidator
{
    /**
     * @param  iterable<SourceIngestionPipelineStep|array<string, mixed>>  $steps
     * @param  array<string, array<string, mixed>>  $descriptors
     */
    public function validate(iterable $steps, array $descriptors, bool $payloadSupplied = true): void
    {
        $steps = collect($steps);
        $first = $steps->first();
        $firstAdapter = $first instanceof SourceIngestionPipelineStep ? $first->adapter_key : ($first['adapter_key'] ?? null);
        $artifact = ! $payloadSupplied
            ? SourceIngestionArtifactType::ExternalSource
            : ($firstAdapter === 'file_upload' ? SourceIngestionArtifactType::UploadedFile : SourceIngestionArtifactType::PreservedPayload);
        $acquisitionCount = 0;
        $position = 0;

        foreach ($steps as $step) {
            $position++;
            $adapterKey = $step instanceof SourceIngestionPipelineStep
                ? $step->adapter_key
                : (string) ($step['adapter_key'] ?? '');
            $descriptor = $descriptors[$adapterKey] ?? null;

            if ($descriptor === null || ! ($descriptor['executable'] ?? false)) {
                throw ValidationException::withMessages([
                    'pipeline' => "The adapter [{$adapterKey}] is not executable in this release.",
                ]);
            }

            $stage = $descriptor['stage'];
            $acceptedArtifact = $descriptor['accepts'];
            if ($acceptedArtifact !== $artifact->value) {
                throw ValidationException::withMessages([
                    'pipeline' => "Step {$position} [{$adapterKey}] expects [{$acceptedArtifact}] but the pipeline currently produces [{$artifact->value}].",
                ]);
            }

            if ($stage === SourceIngestionAdapterStage::Acquisition->value) {
                $acquisitionCount++;
                if ($acquisitionCount > 1) {
                    throw ValidationException::withMessages(['pipeline' => 'A pipeline may contain only one acquisition adapter.']);
                }
            }

            $artifact = SourceIngestionArtifactType::from($descriptor['produces']);
        }

        if ($position === 0) {
            throw ValidationException::withMessages(['pipeline' => 'A pipeline must contain at least one adapter.']);
        }

        if ($artifact !== SourceIngestionArtifactType::SourceRecords) {
            throw ValidationException::withMessages([
                'pipeline' => 'This pipeline ends with a data-acquisition step, which only retrieves the source payload. Add a File parser step after it so the pipeline can convert the payload into source records. Valid examples: API pull -> File parser or SFTP pickup -> File parser.',
            ]);
        }
    }
}
