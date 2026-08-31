<?php

namespace App\Services\SourceIngestionPipelines\Pipes;

use App\Services\SourceIngestionPipelines\IngestionPipelineContext;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

final class ApiPullPipe
{
    /** @param array<string, mixed> $configuration */
    public function __construct(private readonly array $configuration) {}

    public function handle(IngestionPipelineContext $context, Closure $next): IngestionPipelineContext
    {
        $connectionName = (string) ($this->configuration['connection'] ?? '');
        $connection = config("services.ingestion_api_connections.{$connectionName}");
        $path = (string) ($this->configuration['path'] ?? '');

        if (! is_array($connection) || ! filled($connection['base_url'] ?? null)) {
            throw ValidationException::withMessages(['payload' => 'The configured API connection is unavailable.']);
        }
        if ($path === '' || ! str_starts_with($path, '/') || str_starts_with($path, '//') || parse_url($path, PHP_URL_HOST) !== null) {
            throw ValidationException::withMessages(['payload' => 'The API request path must be a relative path.']);
        }

        try {
            $request = Http::baseUrl(rtrim((string) $connection['base_url'], '/'))
                ->timeout(30)
                ->connectTimeout(10)
                ->retry([100, 500], throw: false);
            if (filled($connection['token'] ?? null)) {
                $request = $request->withToken((string) $connection['token']);
            }
            $response = $request->get($path, is_array($this->configuration['query'] ?? null) ? $this->configuration['query'] : []);
            if ($response->failed()) {
                throw new RequestException($response);
            }
            $payload = $response->body();
            if (strlen($payload) > 102400 * 1024) {
                throw ValidationException::withMessages(['payload' => 'The API response exceeds the 100 MB intake limit.']);
            }
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (ConnectionException|RequestException) {
            throw ValidationException::withMessages(['payload' => 'The API source could not be retrieved.']);
        }

        $context->payload = $payload;
        $context->metadata['format'] = strtoupper((string) ($this->configuration['format'] ?? 'JSON'));
        $context->manifest['acquisition'] = [
            'adapter' => 'api_pull',
            'connection' => $connectionName,
            'path' => $path,
            'status' => $response->status(),
            'payload_checksum' => hash('sha256', $payload),
            'payload_bytes' => strlen($payload),
        ];

        return $next($context);
    }
}
