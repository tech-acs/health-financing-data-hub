<?php

namespace App\Services;

use App\Models\AccountingRound;
use App\Models\ExchangeDataset;
use App\Models\IchaClassification;
use App\Models\User;
use App\Services\Exchange\ExchangeDatasetService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class NhaRevenueService
{
    public function __construct(
        private readonly ExchangeDatasetService $exchange,
        private readonly SourceAuthorizationGrantService $grants,
        private readonly DisplaySettings $displaySettings,
    ) {}

    /** @return Collection<int, ExchangeDataset> */
    public function candidates(User $actor): Collection
    {
        return $this->exchange->catalogue($actor)->filter(fn (ExchangeDataset $dataset): bool => $this->compatible($dataset))->values();
    }

    public function compatible(ExchangeDataset $dataset): bool
    {
        if (($dataset->metadata['data_type'] ?? null) !== 'REVENUE' || ($dataset->metadata['quality']['status'] ?? null) !== 'PASSED'
            || blank($dataset->metadata['dataset_key'] ?? null)) {
            return false;
        }
        foreach ([
            'period' => ['string', 'reporting period'],
            'geography' => ['string', 'reporting geography'],
            'value' => ['decimal', 'financing scheme revenue amount'],
            'FS' => ['string', 'SHA 2011 financing source'],
            'FS_version' => ['string', 'SHA classification version'],
            'HF' => ['string', 'SHA 2011 health financing scheme'],
            'HF_version' => ['string', 'SHA classification version'],
        ] as $name => [$type, $meaning]) {
            $field = collect($dataset->metadata['fields'] ?? [])->firstWhere('name', $name);
            if (($field['type'] ?? null) !== $type || ($field['meaning'] ?? null) !== $meaning) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, array<string, mixed>>  $selections
     * @return array{inputs: array<int, array<string, mixed>>, rows: array<int, array<string, mixed>>, findings: array<int, string>}
     */
    public function select(User $actor, AccountingRound $round, string $period, string $geography, array $selections): array
    {
        $inputs = [];
        $rows = [];
        $seen = [];
        $coordinates = [];
        $basis = null;
        foreach ($selections as $selection) {
            $dataset = $this->exchange->processingInput($actor, (int) $selection['exchange_dataset_id']);
            if (isset($seen[$dataset->id]) || ! $this->compatible($dataset)) {
                throw ValidationException::withMessages(['revenue_inputs' => "Revenue input #{$dataset->id} is duplicated or lacks the required revenue field meanings and passed quality."]);
            }
            $seen[$dataset->id] = true;
            $amountField = collect($dataset->metadata['fields'])->firstWhere('name', 'value');
            if (($amountField['currency'] ?? null) !== $round->reporting_currency
                || ($dataset->metadata['accounting_basis'] ?? null) === null
                || ($basis !== null && $basis !== $dataset->metadata['accounting_basis'])) {
                throw ValidationException::withMessages(['revenue_inputs' => "Revenue input #{$dataset->id} has an incompatible currency or accounting basis."]);
            }
            $basis = $dataset->metadata['accounting_basis'];
            foreach ($dataset->metadata['access_conditions'] ?? [] as $condition) {
                $scope = $condition['scope'] ?? [];
                if (! isset($condition['grant_id'], $scope['concept'], $scope['period'], $scope['geography'])
                    || ! in_array($scope['period'], [$period, '*'], true)
                    || ! in_array($scope['geography'], [$geography, '*'], true)
                    || ! $this->grants->permitsUse((int) $condition['grant_id'], [...$scope, 'period' => $period, 'geography' => $geography], 'reuse')) {
                    throw ValidationException::withMessages(['revenue_inputs' => "Revenue input #{$dataset->id} lacks source-use permission for this scope."]);
                }
                $this->grants->authorize($actor, ['grant_id' => $condition['grant_id'], 'concept' => $scope['concept'],
                    'period' => $period, 'geography' => $geography, 'operation' => 'reuse']);
            }
            $matched = false;
            foreach ($dataset->records as $index => $record) {
                $data = $record['data'] ?? [];
                if (($data['period'] ?? null) !== $period || ($data['geography'] ?? null) !== $geography) {
                    continue;
                }
                $matched = true;
                if (! is_numeric($data['value'] ?? null) || BigDecimal::of((string) $data['value'])->isNegative()
                    || isset($data['expenditure_type'])) {
                    throw ValidationException::withMessages(['revenue_inputs' => "Revenue input #{$dataset->id} row ".($index + 1).' is not an observed revenue amount (expenditure rows cannot be used).']);
                }
                foreach (['FS', 'HF'] as $dimension) {
                    $code = $data[$dimension] ?? null;
                    $version = $data[$dimension.'_version'] ?? null;
                    $classification = $round->classifications->first(fn (IchaClassification $item): bool => $item->dimension === $dimension && $item->version === $version);
                    if (! is_string($code) || $classification === null || ! $classification->codes->contains(fn ($item): bool => $item->code === $code && $item->is_selectable)) {
                        throw ValidationException::withMessages(['revenue_inputs' => "Revenue input #{$dataset->id} row ".($index + 1)." has a missing or invalid {$dimension} classification for this round."]);
                    }
                    $maximumLevel = $classification->pivot->getAttribute('maximum_level');
                    $classificationCode = $classification->codes->firstWhere('code', $code);
                    if (is_numeric($maximumLevel) && $classificationCode->level > (int) $maximumLevel) {
                        throw ValidationException::withMessages(['revenue_inputs' => "Revenue input #{$dataset->id} row ".($index + 1)." exceeds the round's {$dimension} classification depth."]);
                    }
                    $coordinates[$dimension][$code] = true;
                }
                $rows[] = ['FS' => $data['FS'], 'FS_version' => $data['FS_version'], 'HF' => $data['HF'],
                    'HF_version' => $data['HF_version'], 'value' => (string) $data['value'],
                    'exchange_version_id' => $dataset->id, 'row' => $index + 1];
            }
            if (! $matched) {
                throw ValidationException::withMessages(['revenue_inputs' => "Revenue input #{$dataset->id} has no records for {$period} / {$geography}."]);
            }
            $inputs[] = ['exchange_version_id' => $dataset->id, 'version_number' => $dataset->version_number,
                'dataset_key' => $dataset->metadata['dataset_key'] ?? null, 'role' => 'Financing revenue',
                'coverage' => $selection['coverage'], 'selection_reason' => $selection['reason'],
                'coverage_status' => $dataset->metadata['coverage_status'] ?? null,
                'accounting_basis' => $basis, 'processing_provenance' => $dataset->metadata['provenance'] ?? null];
        }
        foreach ($coordinates as $dimension => $codes) {
            foreach (array_keys($codes) as $code) {
                foreach (array_keys($codes) as $other) {
                    if ($code !== $other && str_starts_with($other, $code.'.')) {
                        throw ValidationException::withMessages(['revenue_inputs' => "Overlapping parent and child {$dimension} revenue codes {$code} and {$other} cannot be combined."]);
                    }
                }
            }
        }
        if (count($rows) !== count(array_unique(array_map(fn (array $row): string => $row['FS_version'].':'.$row['FS'].'|'.$row['HF_version'].':'.$row['HF'], $rows)))) {
            throw ValidationException::withMessages(['revenue_inputs' => 'Overlapping FS × HF revenue cells require a source-of-record decision before assembly; prepare non-overlapping versions.']);
        }

        return ['inputs' => $inputs, 'rows' => $rows, 'findings' => []];
    }

    /**
     * @param  array<string, mixed>|null  $evidence
     * @return array{status: string, reason: string, rows: array<string, array<string, mixed>>, columns: array<string, array<string, mixed>>, column_totals: array<string, string>, total: ?string, findings: array<int, string>, inputs: array<int, array<string, mixed>>}
     */
    public function table(?array $evidence, ?AccountingRound $round, ?string $che): array
    {
        $unavailable = ['status' => 'Unavailable', 'reason' => 'No eligible financing-revenue evidence was selected for this account.', 'rows' => [], 'columns' => [], 'column_totals' => [], 'total' => null, 'findings' => [], 'inputs' => []];
        if ($evidence === null || ($evidence['rows'] ?? []) === [] || $round === null) {
            return $unavailable;
        }
        $rows = [];
        $columns = [];
        $columnTotals = [];
        $total = BigDecimal::zero();
        foreach ($evidence['rows'] as $record) {
            $fs = $round->classifications->first(fn (IchaClassification $item): bool => $item->dimension === 'FS' && $item->version === $record['FS_version']);
            $hf = $round->classifications->first(fn (IchaClassification $item): bool => $item->dimension === 'HF' && $item->version === $record['HF_version']);
            $rowKey = $record['FS_version'].':'.$record['FS'];
            $columnKey = $record['HF_version'].':'.$record['HF'];
            $rows[$rowKey] ??= ['code' => $record['FS'], 'version' => $record['FS_version'], 'label' => $fs?->codes->firstWhere('code', $record['FS'])->title ?? $record['FS'], 'cells' => [], 'total' => BigDecimal::zero()];
            $columns[$columnKey] ??= ['code' => $record['HF'], 'version' => $record['HF_version'], 'label' => $hf?->codes->firstWhere('code', $record['HF'])->title ?? $record['HF']];
            $value = BigDecimal::of($record['value']);
            $rows[$rowKey]['cells'][$columnKey] = $value;
            $rows[$rowKey]['total'] = $rows[$rowKey]['total']->plus($value);
            $columnTotals[$columnKey] = ($columnTotals[$columnKey] ?? BigDecimal::zero())->plus($value);
            $total = $total->plus($value);
        }
        $format = fn (BigDecimal $value): string => (string) $value->toScale($this->displaySettings->currencyDecimalPlaces(), RoundingMode::HalfUp);
        foreach ($rows as &$row) {
            $row['cells'] = array_map($format, $row['cells']);
            $row['total'] = $format($row['total']);
        }
        unset($row);
        ksort($rows);
        ksort($columns);
        $findings = $evidence['findings'] ?? [];
        if (collect($evidence['inputs'])->contains(fn (array $input): bool => ($input['coverage_status'] ?? null) !== 'COMPLETE')) {
            $findings[] = 'Financing-revenue input coverage has not been verified as complete for its declared scope. Shown classified amounts are partial, not a complete scheme-revenue total.';
        }
        if ($che !== null && ! $total->isEqualTo(BigDecimal::of($che))) {
            $findings[] = 'Revenue differs from recorded CHE by '.$format($total->minus(BigDecimal::of($che))).' '.$round->reporting_currency.'; timing, reserves and accounting adjustments may explain the difference. No expenditure is inferred from revenue.';
        }

        return ['status' => collect($evidence['inputs'])->every(fn (array $input): bool => ($input['coverage_status'] ?? null) === 'COMPLETE') ? 'Ready' : 'Partial',
            'reason' => 'Financing revenue is separate from current expenditure and is not a decomposition of CHE; national completeness is not implied.',
            'rows' => $rows, 'columns' => $columns, 'column_totals' => array_map($format, $columnTotals),
            'total' => $format($total), 'findings' => $findings, 'inputs' => $evidence['inputs']];
    }
}
