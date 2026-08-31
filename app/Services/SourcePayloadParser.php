<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;
use JsonException;
use Spatie\SimpleExcel\SimpleExcelReader;

class SourcePayloadParser
{
    /**
     * @param  array<string, mixed>  $metadata
     * @return array<int, array{concept: string, source_code: ?string, source_label: string, value: int|float|string, unit: string, period: string, geography: string, payload_locator: string, raw_payload: array<string, mixed>}>
     */
    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>  $configuration
     * @return array<int, array{concept: string, source_code: ?string, source_label: string, value: int|float|string, unit: string, period: string, geography: string, payload_locator: string, raw_payload: array<string, mixed>}>
     */
    public function parse(string $payload, string $format, array $metadata, array $configuration = []): array
    {
        $format = strtoupper($format);
        $records = match ($format) {
            'JSON' => $this->jsonRecords($payload, $configuration),
            'CSV' => $this->csvRecords($payload, (int) ($configuration['header_row'] ?? 1)),
            'XLSX' => $this->xlsxRecords($payload, $configuration),
            default => throw ValidationException::withMessages(['payload' => "The file format [{$format}] is not supported by the File Parser."]),
        };

        return collect($records)
            ->map(fn (array $record): array => $this->mapFields($record, $configuration['field_mapping'] ?? []))
            ->map(fn (array $record, int $index): array => $this->normalizeRecord($record, $metadata, $format, $index))
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function jsonRecords(string $payload, array $configuration): array
    {
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages(['payload' => 'The JSON payload could not be parsed.']);
        }

        $records = $this->valueAtPath($decoded, $configuration['records_path'] ?? null);
        $records ??= is_array($decoded) && isset($decoded['records']) ? $decoded['records'] : $decoded;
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
    private function csvRecords(string $payload, int $headerRow): array
    {
        $lines = array_values(array_filter(preg_split('/\r\n|\r|\n/', $payload) ?: [], fn (string $line): bool => trim($line) !== ''));
        if ($headerRow < 1 || ! isset($lines[$headerRow - 1])) {
            throw ValidationException::withMessages(['payload' => 'The configured CSV header row does not exist.']);
        }
        $lines = array_slice($lines, $headerRow - 1);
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

    /** @return array<int, array<string, mixed>> */
    private function xlsxRecords(string $payload, array $configuration): array
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'source-parser-');
        if ($temporaryPath === false || file_put_contents($temporaryPath.'.xlsx', $payload) === false) {
            throw ValidationException::withMessages(['payload' => 'The XLSX payload could not be prepared for parsing.']);
        }
        $path = $temporaryPath.'.xlsx';
        @unlink($temporaryPath);

        try {
            $reader = SimpleExcelReader::create($path)->trimHeaderRow()->trimValues();
            if (filled($configuration['sheet_name'] ?? null)) {
                $reader = $reader->fromSheetName((string) $configuration['sheet_name']);
            }
            $headerRow = (int) ($configuration['header_row'] ?? 1);
            if ($headerRow < 1) {
                throw ValidationException::withMessages(['payload' => 'The configured XLSX header row must be at least 1.']);
            }
            if ($headerRow > 1) {
                $reader = $reader->headerOnRow($headerRow - 1);
            }

            return $reader->getRows()->map(fn (array $row): array => $row)->all();
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw ValidationException::withMessages(['payload' => 'The XLSX payload could not be parsed or the configured sheet was not found.']);
        } finally {
            @unlink($path);
        }
    }

    /** @param array<string, mixed> $record @param mixed $mapping @return array<string, mixed> */
    private function mapFields(array $record, mixed $mapping): array
    {
        if (! is_array($mapping)) {
            return $record;
        }

        foreach ($mapping as $target => $source) {
            if (is_string($target) && is_string($source)) {
                $value = $this->valueAtPath($record, $source);
                if ($value !== null) {
                    $record[$target] = $value;
                }
            }
        }

        return $record;
    }

    private function valueAtPath(mixed $value, mixed $path): mixed
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        foreach (explode('.', $path) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $metadata
     * @return array{concept: string, source_code: ?string, source_label: string, value: int|float|string, unit: string, period: string, geography: string, payload_locator: string, raw_payload: array<string, mixed>}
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

        return [
            'concept' => $concept,
            'source_code' => filled($record['source_code'] ?? null) ? (string) $record['source_code'] : null,
            'source_label' => $sourceLabel,
            'value' => $value,
            'unit' => $unit,
            'period' => $period,
            'geography' => $geography,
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

        if ($recordKey === 'geography' && $actual !== '') {
            return $actual;
        }

        if ($actual === '' || $actual !== $expected) {
            throw ValidationException::withMessages(['payload' => "Every record {$recordKey} must match the submission envelope."]);
        }

        return $actual;
    }
}
