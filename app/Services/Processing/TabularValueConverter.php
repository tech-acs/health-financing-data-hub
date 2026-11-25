<?php

namespace App\Services\Processing;

class TabularValueConverter
{
    /**
     * @param  array<string, mixed>  $field
     * @return array{value: string|bool|null, state: string, trimmed: bool}
     */
    public function convert(mixed $source, bool $present, array $field): array
    {
        $value = is_string($source) && ($field['trim'] ?? false) ? trim($source) : $source;
        $state = match (true) {
            ! $present => 'absent',
            $source === null => 'null',
            $value === '' => 'empty',
            in_array($value, $field['missing_tokens'] ?? [], true) => 'missing_token',
            default => 'present',
        };
        $result = ['value' => null, 'state' => $state, 'trimmed' => $value !== $source];
        if ($state !== 'present') {
            return $result;
        }
        $type = $field['type'] ?? 'text';
        $converted = match ($type) {
            'text' => is_string($value) ? $value : null,
            'integer', 'decimal' => is_string($value) ? $this->number($value, $field) : null,
            'boolean' => in_array($value, $field['true_tokens'], true) ? true
                : (in_array($value, $field['false_tokens'], true) ? false : null),
            'date' => is_string($value) ? $this->date($value, $field['date_format']) : null,
            default => null,
        };
        $result['value'] = $converted;
        $result['state'] = $converted === null ? 'invalid' : 'present';

        return $result;
    }

    /** @param array<string, mixed> $field */
    private function number(string $value, array $field): ?string
    {
        $decimal = $field['type'] === 'decimal';
        $group = $field['group_separator'];
        $integerPattern = $group === '' ? '[0-9]+' : '(?:[0-9]+|[0-9]{1,3}(?:'.preg_quote($group, '/').'[0-9]{3})+)';
        $fractionPattern = $decimal ? '(?:'.preg_quote($field['decimal_separator'], '/').'([0-9]+))?' : '';
        if (! preg_match('/^([+-]?)('.$integerPattern.')'.$fractionPattern.'$/D', $value, $matches)) {
            return null;
        }
        $whole = ltrim($group === '' ? $matches[2] : str_replace($group, '', $matches[2]), '0');
        $fraction = $matches[3] ?? '';
        if ($decimal && (strlen($fraction) > $field['scale'] || strlen($whole) > $field['precision'] - $field['scale'])) {
            return null;
        }
        $negative = $matches[1] === '-' && ($whole !== '' || trim($fraction, '0') !== '');

        return ($negative ? '-' : '').($whole === '' ? '0' : $whole)
            .($decimal && $field['scale'] > 0 ? '.'.str_pad($fraction, $field['scale'], '0') : '');
    }

    private function date(string $value, string $format): ?string
    {
        if (str_contains($value, "\0")) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!'.$format, $value);

        return $date !== false && $date->format($format) === $value && $date->format('H:i:s') === '00:00:00'
            && $date->format('Y') !== '0000' ? $date->format('Y-m-d') : null;
    }
}
