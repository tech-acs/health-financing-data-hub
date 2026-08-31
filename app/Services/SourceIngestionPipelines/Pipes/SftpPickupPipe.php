<?php

namespace App\Services\SourceIngestionPipelines\Pipes;

use App\Services\SourceIngestionPipelines\IngestionPipelineContext;
use Closure;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class SftpPickupPipe
{
    private const MAX_PAYLOAD_BYTES = 104857600;

    /** @param array<string, mixed> $configuration */
    public function __construct(private readonly array $configuration) {}

    public function handle(IngestionPipelineContext $context, Closure $next): IngestionPipelineContext
    {
        $diskName = (string) ($this->configuration['disk'] ?? '');
        $remotePath = (string) ($this->configuration['remote_path'] ?? '');

        if ($diskName === '' || $remotePath === '') {
            throw ValidationException::withMessages(['payload' => 'The SFTP disk and remote file path are required.']);
        }
        if (str_starts_with($remotePath, '/') || str_contains($remotePath, '..')) {
            throw ValidationException::withMessages(['payload' => 'The remote file path must stay within the configured disk root.']);
        }

        try {
            $disk = Storage::disk($diskName);
            if (! $disk->exists($remotePath)) {
                throw ValidationException::withMessages(['payload' => 'The configured SFTP source file was not found.']);
            }
            $size = $disk->size($remotePath);
            if ($size > self::MAX_PAYLOAD_BYTES) {
                throw ValidationException::withMessages(['payload' => 'The SFTP source file exceeds the 100 MB intake limit.']);
            }
            $payload = $disk->get($remotePath);
            if (! is_string($payload) || $payload === '') {
                throw ValidationException::withMessages(['payload' => 'The configured SFTP source file is empty or unreadable.']);
            }
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw ValidationException::withMessages(['payload' => 'The SFTP source file could not be retrieved.']);
        }

        $context->payload = $payload;
        $context->metadata['format'] = strtoupper((string) ($this->configuration['format'] ?? 'XLSX'));
        $context->manifest['acquisition'] = [
            'adapter' => 'sftp_pickup',
            'disk' => $diskName,
            'remote_path' => $remotePath,
            'payload_checksum' => hash('sha256', $payload),
            'payload_bytes' => strlen($payload),
        ];

        return $next($context);
    }
}
