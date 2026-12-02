<?php

namespace App\Services\Processing;

class LegacyTabularPreparation
{
    public function __construct(private readonly RawRecordReader $reader) {}

    /**
     * Preserve the historical preview/workflow interpretation, independently of
     * raw reading and of future versioned tabular preparation configurations.
     *
     * @param  array<string, mixed>  $configuration
     * @return array{array<int, array<string, mixed>>, array<int, string>, array<int, string>}
     */
    public function prepare(string $payload, string $format, array $configuration, ?int $limit = 10, bool $bounded = false): array
    {
        $locators = [];
        $findings = [];
        $records = [];
        if ($format === 'JSON') {
            $decoded = $this->reader->json($payload);
            $records = data_get($decoded, $configuration['records_path'] ?? 'records') ?? $decoded;
            if (! is_array($records) || ! array_is_list($records)) {
                return [[], ['JSON must contain a list of records.'], []];
            }
            if ($limit === null) {
                foreach ($records as $index => $record) {
                    $locators[] = 'json:'.($configuration['records_path'] ?? 'records').':'.$index;
                }
            }
        } elseif ($format === 'CSV') {
            $headerRow = max(1, (int) ($configuration['header_row'] ?? 1));
            $headers = [];
            foreach ($this->reader->csv($payload, escape: '\\') as $raw) {
                $row = $raw['record'];
                if ($row < $headerRow) {
                    continue;
                }
                $values = $raw['values'];
                if ($row === $headerRow) {
                    $headers = $values;
                    if (in_array('', $headers, true) || count(array_unique($headers)) !== count($headers)) {
                        $findings[] = 'Header contains empty or duplicate column names.';
                    }

                    continue;
                }
                if ($bounded && (count($records) >= 10 || count($findings) >= 10)) {
                    break;
                }
                if ($values === [null]) {
                    continue;
                }
                if (count($values) !== count($headers)) {
                    $findings[] = 'Row '.$row.' has a different column count.';

                    continue;
                }
                if ($limit === null || count($records) < $limit) {
                    if ($limit === null) {
                        $locators[] = 'csv:byte:'.$raw['offset'];
                    }
                    $records[] = array_combine($headers, $values);
                }
            }
        } else {
            $headerRow = max(1, (int) ($configuration['header_row'] ?? 1));
            $headers = [];
            $nonemptyRow = 0;
            $sheetName = filled($configuration['sheet_name'] ?? null) ? $configuration['sheet_name'] : null;
            $source = $format === 'XLS'
                ? $this->reader->xls($payload, $sheetName, $bounded ? 1001 : null, ! $bounded)
                : $this->reader->xlsx($payload, $sheetName);
            foreach ($source as $raw) {
                if ($raw['empty']) {
                    continue;
                }
                $nonemptyRow++;
                if ($nonemptyRow < $headerRow) {
                    continue;
                }
                if ($nonemptyRow === $headerRow) {
                    $headers = $bounded ? $raw['values'] : array_map(fn (mixed $value): string => trim($value), $raw['values']);

                    continue;
                }
                if ($bounded && count($records) >= 10) {
                    break;
                }
                $values = array_replace($raw['values'], $raw['formula_results']);
                ksort($values);
                $values = array_pad(array_slice($values, 0, count($headers)), count($headers), '');
                $row = array_combine($headers, $values);
                if (! $bounded) {
                    $row = array_map(fn (mixed $value): mixed => is_string($value) ? trim($value) : $value, $row);
                }
                if ($limit === null || count($records) < $limit) {
                    if ($limit === null) {
                        $locators[] = strtolower($format).':'.($configuration['sheet_name'] ?? 'first-sheet').':row:'.$raw['row'];
                    }
                    $records[] = $row;
                }
            }
        }
        if ($records === []) {
            $findings[] = 'No data rows were found. Check the configured sheet and header row.';
        }
        $headers = [];
        foreach ($records as $index => $record) {
            if (! is_array($record) || array_is_list($record)) {
                $findings[] = 'Row '.($index + 1).' is not a keyed record.';

                continue;
            }
            if ($headers === []) {
                $headers = array_keys($record);
            } elseif (array_keys($record) !== $headers) {
                $findings[] = 'Row '.($index + 1).' has different columns from the first row.';
            }
        }
        $mapping = $configuration['field_mapping'] ?? [];
        $preview = array_slice(array_values(array_filter($records, 'is_array')), 0, $limit);
        if (is_array($mapping)) {
            $preview = array_map(function (array $record) use ($mapping): array {
                foreach ($mapping as $target => $source) {
                    if (is_string($target) && is_string($source) && data_get($record, $source) !== null) {
                        $record[$target] = data_get($record, $source);
                    }
                }

                return $record;
            }, $preview);
        }

        return [$preview, array_values(array_unique($findings)), $locators];
    }
}
