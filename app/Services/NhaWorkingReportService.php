<?php

namespace App\Services;

use App\Models\ExchangeDataset;
use App\Models\IchaClassification;
use App\Models\User;
use App\Services\Exchange\ExchangeDatasetService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class NhaWorkingReportService
{
    public function __construct(private readonly ExchangeDatasetService $exchange) {}

    /** @return Collection<int, ExchangeDataset> */
    public function datasets(User $actor): Collection
    {
        return $this->exchange->catalogue($actor)->filter($this->hasRequiredFields(...))->values();
    }

    /** @return array<string, mixed> */
    public function report(User $actor, int $datasetId): array
    {
        $dataset = $this->exchange->detail($actor, ExchangeDataset::query()->findOrFail($datasetId));
        if (! $this->hasRequiredFields($dataset)) {
            $this->invalid('The dataset must be an admitted, observed SHA table with period, geography, expenditure_type, value, currency, HC and HC_version fields.');
        }
        if ($dataset->records === []) {
            $this->invalid('The selected dataset has no expenditure rows.');
        }

        $scope = null;
        $current = [];
        $capital = BigDecimal::zero();
        $hasCapital = false;
        $hcVersion = null;
        $hfVersion = null;
        $withHf = in_array('HF', array_column($dataset->metadata['fields'], 'name'), true)
            || in_array('HF_version', array_column($dataset->metadata['fields'], 'name'), true);

        foreach ($dataset->records as $index => $record) {
            $row = $record['data'] ?? null;
            $number = $index + 1;
            if (! is_array($row) || ! in_array($row['expenditure_type'] ?? null, ['CURRENT', 'CAPITAL'], true)
                || ! is_string($row['period'] ?? null) || trim($row['period']) === ''
                || ! is_string($row['geography'] ?? null) || trim($row['geography']) === ''
                || ! is_string($row['currency'] ?? null) || trim($row['currency']) === ''
                || ! is_scalar($row['value'] ?? null)
                || preg_match('/^\d+(?:\.\d{1,2})?$/D', (string) $row['value']) !== 1) {
                $this->invalid("Row {$number} needs a period, geography, currency, expenditure type and non-negative numeric value with at most two decimal places.");
            }
            $rowScope = [$row['period'], $row['geography'], $row['currency']];
            $scope ??= $rowScope;
            if ($scope !== $rowScope) {
                $this->invalid("Row {$number} has a different period, geography or currency. Use a single-scope dataset.");
            }
            $value = BigDecimal::of((string) $row['value']);
            if ($row['expenditure_type'] === 'CAPITAL') {
                $hasCapital = true;
                $capital = $capital->plus($value);

                continue;
            }
            if (! is_string($row['HC'] ?? null) || ! is_string($row['HC_version'] ?? null)
                || trim($row['HC']) === '' || trim($row['HC_version']) === '') {
                $this->invalid("Current expenditure row {$number} needs an HC code and classification version.");
            }
            $hcVersion ??= $row['HC_version'];
            if ($hcVersion !== $row['HC_version']) {
                $this->invalid('Current expenditure rows must use one HC classification version.');
            }
            if ($withHf) {
                if (! is_string($row['HF'] ?? null) || ! is_string($row['HF_version'] ?? null)
                    || trim($row['HF']) === '' || trim($row['HF_version']) === '') {
                    $this->invalid("Current expenditure row {$number} needs an HF code and classification version.");
                }
                $hfVersion ??= $row['HF_version'];
                if ($hfVersion !== $row['HF_version']) {
                    $this->invalid('Current expenditure rows must use one HF classification version.');
                }
            }
            $current[] = $row;
        }
        if ($current === []) {
            $this->invalid('The dataset contains no current expenditure to report.');
        }

        $functions = $this->table($current, 'HC', $hcVersion);
        $schemes = $withHf ? $this->table($current, 'HF', $hfVersion) : null;

        return [
            'dataset' => $dataset, 'period' => $scope[0], 'geography' => $scope[1], 'currency' => $scope[2],
            'functions' => $functions, 'schemes' => $schemes,
            'current_total' => $this->format($this->sum($current)),
            'capital_total' => $hasCapital ? $this->format($capital) : null,
            'hc_version' => $hcVersion, 'hf_version' => $hfVersion,
        ];
    }

    private function hasRequiredFields(ExchangeDataset $dataset): bool
    {
        $fields = collect($dataset->metadata['fields'] ?? [])->pluck('name')->all();

        return ($dataset->metadata['quality']['status'] ?? null) === 'PASSED'
            && ! in_array($dataset->metadata['data_type'] ?? 'OBSERVED', ['MODELED', 'PROJECTED'], true)
            && count(array_intersect(['period', 'geography', 'expenditure_type', 'value', 'currency', 'HC', 'HC_version'], $fields)) === 7;
    }

    /** @param array<int, array<string, mixed>> $rows @return array<int, array{code: string, label: string, value: string}> */
    private function table(array $rows, string $dimension, ?string $version): array
    {
        $classification = IchaClassification::query()->where('dimension', $dimension)
            ->where('version', $version)->where('verification_status', 'VERIFIED')->first();
        if ($classification === null) {
            $this->invalid("The {$dimension} classification version is not verified or available.");
        }
        $codes = collect($rows)->pluck($dimension)->unique()->sort()->values()->all();
        foreach ($codes as $code) {
            foreach ($codes as $other) {
                if ($code !== $other && str_starts_with($other, $code.'.')) {
                    $this->invalid("The {$dimension} rows combine parent {$code} with child {$other}; their totals could overlap.");
                }
            }
        }
        $labels = $classification->codes()->whereIn('code', $codes)->pluck('title', 'code');
        if ($labels->count() !== count($codes)) {
            $this->invalid("One or more {$dimension} codes are absent from the declared classification version.");
        }

        return collect($rows)->groupBy($dimension)->sortKeys()->map(fn (Collection $group, string $code): array => [
            'code' => $code, 'label' => $labels[$code], 'value' => $this->format($this->sum($group->all())),
        ])->values()->all();
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function sum(array $rows): BigDecimal
    {
        return array_reduce($rows, fn (BigDecimal $total, array $row): BigDecimal => $total->plus((string) $row['value']), BigDecimal::zero());
    }

    private function format(BigDecimal $amount): string
    {
        [$whole, $decimal] = explode('.', (string) $amount->toScale(2, RoundingMode::HalfUp));

        return preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole).'.'.$decimal;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['dataset' => $message]);
    }
}
