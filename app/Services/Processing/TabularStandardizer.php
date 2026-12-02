<?php

namespace App\Services\Processing;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TabularStandardizer
{
    public const OUTPUT_NAME_PATTERN = '/^[\pL\pN_][\pL\pN _().,%+\/-]*$/uD';

    public function __construct(private readonly TabularValueConverter $converter) {}

    /**
     * @param  list<array{values: list<mixed>, locator: string}>  $records
     * @param  list<array<string, mixed>>  $columns
     * @return list<array{data: array<string, string|bool|null>, source_states: array<string, string>, lineage: array{source: string}}>
     */
    public function standardize(array $records, array $columns, ?string $format = null, ?string $decimalRounding = 'half_up'): array
    {
        $preview = $this->preview($records, $columns, $format, $decimalRounding);
        if ($preview['errors'] !== []) {
            throw ValidationException::withMessages(['records' => $preview['errors']]);
        }

        return $preview['rows'];
    }

    /**
     * @param  list<array{values: list<mixed>, locator: string}>  $records
     * @param  list<array<string, mixed>>  $columns
     * @return array{rows: list<array{data: array<string, string|bool|null>, source_states: array<string, string>, lineage: array{source: string}}>, errors: list<string>, warnings: list<string>}
     */
    public function preview(array $records, array $columns, ?string $format = null, ?string $decimalRounding = 'half_up'): array
    {
        Validator::make(['columns' => $columns], [
            'columns' => ['required', 'array', 'min:1', 'max:100'],
            'columns.*.position' => ['required', 'integer', 'min:1'],
            'columns.*.name' => ['required', 'string', 'max:100', 'distinct:strict', 'regex:'.self::OUTPUT_NAME_PATTERN],
            'columns.*.type' => ['required', 'in:text,integer,decimal,boolean,date'],
            'columns.*.meaning' => ['required', 'string', 'max:1000'],
            'columns.*.required' => ['sometimes', 'boolean'],
            'columns.*.trim' => ['sometimes', 'boolean'],
            'columns.*.group_separator' => ['sometimes', Rule::in(['', '.', ',', ' '])],
            'columns.*.decimal_separator' => ['sometimes', Rule::in(['.', ','])],
            'columns.*.precision' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'columns.*.scale' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'columns.*.date_format' => ['sometimes', 'in:Y-m-d,d/m/Y,m/d/Y,d.m.Y,Y/m/d,Ymd'],
            'columns.*.true_tokens' => ['sometimes', 'array'],
            'columns.*.false_tokens' => ['sometimes', 'array'],
            'columns.*.missing_tokens' => ['sometimes', 'array'],
        ])->validate();

        foreach ($columns as $column) {
            if ($column['type'] === 'decimal'
                && (($column['scale'] ?? 10) > ($column['precision'] ?? 1000)
                    || ($column['decimal_separator'] ?? '.') === ($column['group_separator'] ?? ''))) {
                throw ValidationException::withMessages(['columns' => 'Decimal precision, scale, or separators are invalid.']);
            }
            if ($column['type'] === 'boolean'
                && array_intersect($column['true_tokens'] ?? ['true', '1'], $column['false_tokens'] ?? ['false', '0']) !== []) {
                throw ValidationException::withMessages(['columns' => 'True and false tokens must not overlap.']);
            }
        }

        $output = [];
        $errors = [];
        $warnings = [];
        foreach ($records as $record) {
            $data = [];
            $states = [];
            foreach ($columns as $column) {
                $index = $column['position'] - 1;
                $field = [
                    ...$column,
                    'group_separator' => $column['group_separator'] ?? '',
                    'decimal_separator' => $column['decimal_separator'] ?? '.',
                    'precision' => $column['precision'] ?? 1000,
                    'scale' => $column['scale'] ?? 10,
                    'true_tokens' => $column['true_tokens'] ?? ['true', '1'],
                    'false_tokens' => $column['false_tokens'] ?? ['false', '0'],
                    'date_format' => $column['date_format'] ?? 'Y-m-d',
                    'round_to_scale' => $decimalRounding === 'half_up',
                ];
                $source = $record['values'][$index] ?? null;
                if (in_array($format, ['XLS', 'XLSX'], true) && in_array($field['type'], ['text', 'integer', 'decimal', 'boolean'], true)
                    && (is_int($source) || (is_float($source) && is_finite($source)))) {
                    $source = json_encode($source, JSON_THROW_ON_ERROR);
                }
                $value = $this->converter->convert($source, array_key_exists($index, $record['values']), $field);
                if ($value['state'] === 'invalid' || (($column['required'] ?? false) && $value['state'] !== 'present')) {
                    $errors[] = "{$record['locator']}: column {$column['name']} has an invalid or missing value.";
                }
                if ($value['rounded']) {
                    $warnings[] = "{$record['locator']}: column {$column['name']} rounded to {$field['scale']} decimal places (half up).";
                }
                $data[$column['name']] = $value['value'];
                $states[$column['name']] = $value['state'];
            }
            $output[] = ['data' => $data, 'source_states' => $states, 'lineage' => ['source' => $record['locator']]];
        }

        if ($output === []) {
            $errors[] = 'The selected dataset has no data rows.';
        }

        return ['rows' => $output, 'errors' => $errors, 'warnings' => $warnings];
    }
}
