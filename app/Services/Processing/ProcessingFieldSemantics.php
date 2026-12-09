<?php

namespace App\Services\Processing;

use Illuminate\Validation\ValidationException;

class ProcessingFieldSemantics
{
    /** @param array<string, array<int, array<string, mixed>>> $fieldsByNode @param array<string, mixed> $step @return array<int, array<string, mixed>> */
    public function advance(array $fieldsByNode, array $step): array
    {
        $sourceFields = $fieldsByNode[$step['input']] ?? [];

        return match ($step['type']) {
            'map' => $this->map($sourceFields, $step['mapping']['fields']),
            'check' => $sourceFields,
            'convert_unit' => $this->convertUnit($sourceFields, $step),
            'extract_pdf' => array_map(fn (string $name): array => ['name' => $name, 'type' => 'string'], $step['columns']),
            'aggregate' => $this->aggregate($sourceFields, $step),
            'union' => $this->union($sourceFields, $fieldsByNode[$step['with']] ?? []),
            'join' => [...$sourceFields, ...collect($fieldsByNode[$step['with']] ?? [])->flatMap(function (array $field) use ($step): array {
                return collect($step['select'])->where('field', $field['name'])->map(fn (array $selection): array => [...$field, 'name' => $selection['as']])->all();
            })->all()],
            default => throw ValidationException::withMessages(['steps' => 'The pinned workflow contains an unsupported step. Ask a manager to configure a supported workflow.']),
        };
    }

    /** @param array<int, array<string, mixed>> $fields @param array<string, mixed> $step @return array<int, array<string, mixed>> */
    private function convertUnit(array $fields, array $step): array
    {
        $source = collect($fields)->firstWhere('name', $step['value_field']);
        if ($source === null || ($source['unit'] ?? null) !== $step['source_unit'] || filled($source['currency'] ?? null)) {
            throw ValidationException::withMessages(['steps' => 'Conversion requires a pinned source field description with the declared source unit and no currency.']);
        }
        if (collect($fields)->contains('name', $step['target_field'])) {
            throw ValidationException::withMessages(['steps' => 'The conversion target field already exists in the source description.']);
        }

        return [...$fields, [...$source, 'name' => $step['target_field'], 'type' => 'decimal', 'unit' => $step['target_unit']]];
    }

    /** @param array<int, array<string, mixed>> $fields @param array<string, mixed> $step @return array<int, array<string, mixed>> */
    private function aggregate(array $fields, array $step): array
    {
        $output = array_values(array_filter($fields, fn (array $field): bool => in_array($field['name'], [...$step['group_by'], $step['value_field']], true)
            && (! isset($step['target_level']) || $field['name'] !== 'geography')));
        if (isset($step['target_level'])) {
            $output[] = ['name' => 'geography', 'type' => 'string', 'meaning' => 'Geography code at '.$step['target_level'].' level'];
        }

        return $output;
    }

    /** @param array<int, array<string, mixed>> $left @param array<int, array<string, mixed>> $right @return array<int, array<string, mixed>> */
    private function union(array $left, array $right): array
    {
        foreach ($left as $field) {
            foreach ($right as $other) {
                if ($field['name'] !== $other['name']) {
                    continue;
                }
                foreach (['meaning', 'unit', 'currency'] as $attribute) {
                    if (($field[$attribute] ?? null) !== ($other[$attribute] ?? null)) {
                        throw ValidationException::withMessages(['steps' => 'Combined input field '.$field['name'].' has incompatible '.$attribute.'. Choose compatible versions or ask a manager to resolve the mapping before rerunning.']);
                    }
                }
            }
        }

        return [...$left, ...$right];
    }

    /** @param array<int, array<string, mixed>> $fields @param array<int, array<string, mixed>> $mappings @return array<int, array<string, mixed>> */
    private function map(array $fields, array $mappings): array
    {
        $mapped = [];
        foreach ($mappings as $mapping) {
            foreach ($fields as $field) {
                if ($field['name'] !== $mapping['source']) {
                    continue;
                }
                $meaning = $field['meaning'] ?? null;
                if (isset($mapping['source_meaning']) || isset($mapping['target_meaning']) || isset($mapping['meaning_resolution'])) {
                    if ($meaning !== ($mapping['source_meaning'] ?? null) || blank($mapping['target_meaning'] ?? null) || blank($mapping['meaning_resolution'] ?? null)) {
                        throw ValidationException::withMessages(['steps' => $mapping['source'].' meaning resolution must match its pinned source meaning and declare a target meaning and rationale.']);
                    }
                    $meaning = $mapping['target_meaning'];
                }
                $mapped[] = [...$field, 'name' => $mapping['target'], 'meaning' => $meaning];
            }
        }

        return $mapped;
    }
}
