<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;
use JsonException;

class SourcePayloadParser
{
    /**
     * @param  array<string, mixed>  $metadata
     * @return array<int, array{concept: string, source_code: ?string, source_label: string, value: int|float|string, unit: string, period: string, geography: string, grain: string, payload_locator: string, raw_payload: array<string, mixed>}>
     */
    public function parse(string $payload, string $format, array $metadata): array
    {
        $format = strtoupper($format);
        $records = match ($format) {
            'JSON' => $this->jsonRecords($payload),
            'CSV' => $this->csvRecords($payload),
            default => [],
        };

        return collect($records)
            ->map(fn (array $record, int $index): array => $this->normalizeRecord($record, $metadata, $format, $index))
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function jsonRecords(string $payload): array
    {
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages(['payload' => 'The JSON payload could not be parsed.']);
        }

        $records = is_array($decoded) && isset($decoded['records']) ? $decoded['records'] : $decoded;
        if (! is_array($records) || ! array_is_list($records)) {
            throw ValidationException::withMessages(['payload' => 'The JSON payload must be a record list or contain a records list.']);
        }

        return array_map(function (mixed $record): array {
            if (! is_array($record)) {
                throw ValidationException::withMessages(['payload' => 'Every payload record must be an object.']);
            }

            return $record;
        }, $records);
    }

    /** @return array<int, array<string, mixed>> */
    private function csvRecords(string $payload): array
    {
        $lines = array_values(array_filter(preg_split('/\r\n|\r|\n/', $payload) ?: [], fn (string $line): bool => trim($line) !== ''));
        if (count($lines) < 2) {
            throw ValidationException::withMessages(['payload' => 'The CSV payload must contain a header and at least one record.']);
        }

        $headers = array_map(fn (string $header): string => trim($header), str_getcsv(array_shift($lines)));
        if (count(array_filter($headers)) !== count($headers) || count(array_unique($headers)) !== count($headers)) {
            throw ValidationException::withMessages(['payload' => 'The CSV payload has missing or duplicate column names.']);
        }

        return array_map(function (string $line) use ($headers): array {
            $values = str_getcsv($line);
            if (count($values) !== count($headers)) {
                throw ValidationException::withMessages(['payload' => 'Every CSV record must match the header column count.']);
            }

            return array_combine($headers, $values);
        }, $lines);
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $metadata
     * @return array{concept: string, source_code: ?string, source_label: string, value: int|float|string, unit: string, period: string, geography: string, grain: string, payload_locator: string, raw_payload: array<string, mixed>}
     */
    private function normalizeRecord(array $record, array $metadata, string $format, int $index): array
    {
        $concepts = is_array($metadata['concepts'] ?? null) ? $metadata['concepts'] : [];
        $concept = (string) ($record['concept'] ?? (count($concepts) === 1 ? $concepts[0] : ''));
        $sourceLabel = trim((string) ($record['source_label'] ?? ''));
        $value = $record['value'] ?? null;

        if ($concept === '' || ! in_array($concept, $concepts, true)) {
            throw ValidationException::withMessages(['payload' => 'Every record must identify a concept declared by the submission envelope.']);
        }
        if ($sourceLabel === '') {
            throw ValidationException::withMessages(['payload' => 'Every record must include a source_label.']);
        }
        if (! is_numeric($value)) {
            throw ValidationException::withMessages(['payload' => 'Every record must include a numeric value.']);
        }

        $unit = $this->envelopeValue($record, $metadata, 'unit', 'units');
        $period = $this->envelopeValue($record, $metadata, 'period');
        $geography = $this->envelopeValue($record, $metadata, 'geography');
        $grain = $this->envelopeValue($record, $metadata, 'grain');

        return [
            'concept' => $concept,
            'source_code' => filled($record['source_code'] ?? null) ? (string) $record['source_code'] : null,
            'source_label' => $sourceLabel,
            'value' => $value,
            'unit' => $unit,
            'period' => $period,
            'geography' => $geography,
            'grain' => $grain,
            'payload_locator' => $format === 'JSON' ? "/records/{$index}" : 'row:'.($index + 2),
            'raw_payload' => $record,
        ];
    }

    /** @param array<string, mixed> $record @param array<string, mixed> $metadata */
    private function envelopeValue(array $record, array $metadata, string $recordKey, ?string $metadataKey = null): string
    {
        $metadataKey ??= $recordKey;
        $expected = (string) ($metadata[$metadataKey] ?? '');
        $actual = (string) ($record[$recordKey] ?? $expected);

        if ($actual === '' || $actual !== $expected) {
            throw ValidationException::withMessages(['payload' => "Every record {$recordKey} must match the submission envelope."]);
        }

        return $actual;
    }
}
