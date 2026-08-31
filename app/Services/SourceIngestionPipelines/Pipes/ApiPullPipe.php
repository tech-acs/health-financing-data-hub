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

        $headers = $this->headers($connection);
        $token = filled($connection['token'] ?? null) ? (string) $connection['token'] : null;
        $username = filled($connection['basic_username'] ?? null) ? (string) $connection['basic_username'] : null;
        $password = filled($connection['basic_password'] ?? null) ? (string) $connection['basic_password'] : null;
        $hasBasicCredentials = $username !== null || $password !== null;
        $authorizationHeader = $this->headerValue($headers, 'Authorization');

        if ($hasBasicCredentials && ($username === null || $password === null)) {
            throw ValidationException::withMessages(['payload' => 'The API Basic authentication configuration is incomplete.']);
        }
        if (($token !== null && $hasBasicCredentials) || ($authorizationHeader !== null && ($token !== null || $hasBasicCredentials))) {
            throw ValidationException::withMessages(['payload' => 'The API connection has conflicting authentication settings.']);
        }

        $expectedContentType = $this->mediaType($connection['expected_content_type'] ?? null);
        $acceptHeader = $this->headerValue($headers, 'Accept');
        if ($expectedContentType !== null && $acceptHeader !== null && $this->mediaType($acceptHeader) !== $expectedContentType) {
            throw ValidationException::withMessages(['payload' => 'The API connection has conflicting response content-type settings.']);
        }

        try {
            $request = Http::baseUrl(rtrim((string) $connection['base_url'], '/'))
                ->timeout(30)
                ->connectTimeout(10)
                ->retry([100, 500], throw: false);
            if ($token !== null) {
                $request = $request->withToken($token);
            } elseif ($hasBasicCredentials) {
                $request = $request->withBasicAuth($username, $password);
            }
            if ($headers !== []) {
                $request = $request->withHeaders($headers);
            }
            if ($expectedContentType !== null) {
                $request = $request->accept($expectedContentType);
            }
            $response = $request->get($path, is_array($this->configuration['query'] ?? null) ? $this->configuration['query'] : []);
            if ($response->failed()) {
                throw new RequestException($response);
            }
            $actualContentType = $this->mediaType($response->header('Content-Type'));
            if ($expectedContentType !== null && $actualContentType !== $expectedContentType) {
                throw ValidationException::withMessages(['payload' => 'The API response content type does not match the configured expected content type.']);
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
            'content_type' => $actualContentType,
            'payload_checksum' => hash('sha256', $payload),
            'payload_bytes' => strlen($payload),
        ];

        return $next($context);
    }

    /** @return array<string, string> */
    private function headers(array $connection): array
    {
        $headers = $connection['headers'] ?? [];
        if (! is_array($headers)) {
            throw ValidationException::withMessages(['payload' => 'The API connection headers must be an object.']);
        }

        foreach ($headers as $name => $value) {
            if (! is_string($name) || trim($name) === '' || (! is_string($value) && ! is_numeric($value))) {
                throw ValidationException::withMessages(['payload' => 'The API connection headers must contain string names and values.']);
            }
        }

        return array_map(static fn (string|int|float $value): string => (string) $value, $headers);
    }

    private function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as $headerName => $value) {
            if (strcasecmp($headerName, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    private function mediaType(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return strtolower(trim(explode(';', $value, 2)[0]));
    }
}
