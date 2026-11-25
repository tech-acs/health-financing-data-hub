<?php

namespace App\Services\SourceIngestionPipelines\Pipes;

use App\Services\SourceIngestionPipelines\IngestionPipelineContext;
use Closure;
use Illuminate\Validation\ValidationException;

class FileUploadPipe
{
    public function handle(IngestionPipelineContext $context, Closure $next): IngestionPipelineContext
    {
        if ($context->payload === '' && ! ($context->metadata['uploaded'] ?? false)) {
            throw ValidationException::withMessages(['file' => 'Upload a source file for this pipeline.']);
        }

        $context->manifest['acquisition'] = ['adapter' => 'file_upload'];

        return $next($context);
    }
}
