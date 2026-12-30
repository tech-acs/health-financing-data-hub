<?php

namespace App\Services;

use App\Enums\ShaCoverageStatus;
use App\Enums\ShaReconciliationStatus;
use App\Models\AccountingRound;
use App\Models\ExchangeDataset;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\ShaReconciliationCheck;
use App\Models\SourceRow;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * @phpstan-type NhaTable array{status: string, reason: string, rows: array<int, array{code: string, label: string, version: string, amount: string}>, unclassified: ?string, findings: list<string>}
 * @phpstan-type NhaCrossTable array{status: string, reason: string, rows: array<string, array{code: string, label: string, version: string, cells: array<string, string>, total: string}>, columns: array<string, array{code: string, label: string, version: string}>, column_totals: array<string, string>, total: ?string, unclassified: ?string, findings: list<string>, details: list<array{code: string, version: string, location: string, amount: string, source: string}>}
 * @phpstan-type NhaResult array{account: ShaAccount, currency: ?string, che: ?string, capital: ?string, hc: NhaTable, hf: NhaTable, hp: NhaTable, hf_hp: NhaCrossTable, hf_hc: NhaCrossTable, hc_hp: NhaCrossTable, fs_hf: array<string, mixed>}
 */
class NhaAccountResultService
{
    public function __construct(private readonly NhaRevenueService $revenues, private readonly DisplaySettings $displaySettings) {}

    /** @return NhaResult */
    public function result(ShaAccount $account): array
    {
        $account->loadMissing(['accountingRound', 'rows.dimensions.classification', 'rows.dimensions.code', 'qualityFindings', 'reconciliationChecks']);
        $current = $account->rows->where('expenditure_type', 'CURRENT');
        $capital = $account->rows->where('expenditure_type', 'CAPITAL');
        $inputIds = collect($account->source_lineage ?? [])->pluck('exchange_version_id')->filter()->all();
        $inputs = ExchangeDataset::query()->where('country_code', $account->country_code)->whereIn('id', $inputIds)->get()->keyBy('id');
        $inputRecords = $inputs->map(fn (ExchangeDataset $dataset): array => $dataset->records);
        $sourceRowIds = collect($account->source_lineage ?? [])->pluck('source_row_id')->filter()->all();
        $sourceRows = SourceRow::query()->where('country_code', $account->country_code)->whereIn('source_row_id', $sourceRowIds)->get()->keyBy('source_row_id');
        $round = $account->accountingRound;

        return [
            'account' => $account,
            'currency' => $account->rows->isEmpty()
                ? ($round instanceof AccountingRound ? $round->reporting_currency : null)
                : $account->rows->first()->unit,
            'che' => $current->isEmpty() || $current->contains(fn (ShaAccountRow $row): bool => $row->value === null) ? null : $this->total($current),
            'capital' => $capital->isEmpty() || $capital->contains(fn (ShaAccountRow $row): bool => $row->value === null) ? null : $this->total($capital),
            'hc' => $this->table($current, 'HC'),
            'hf' => $this->table($current, 'HF'),
            'hp' => $this->table($current, 'HP'),
            'hf_hp' => $this->crossTable($current, $account, 'HP'),
            'hf_hc' => $this->crossTable($current, $account, 'HC', $inputRecords, $sourceRows),
            'hc_hp' => $this->crossTable($current, $account, 'HP', $inputRecords, $sourceRows, 'HC'),
            'fs_hf' => $this->revenues->table($account->revenue_evidence, $round instanceof AccountingRound ? $round->loadMissing('classifications.codes') : null,
                $current->isEmpty() || $current->contains(fn (ShaAccountRow $row): bool => $row->value === null) ? null : $this->total($current)),
        ];
    }

    /** @param Collection<int, ShaAccountRow> $rows @param Collection<int, array<int, array<string, mixed>>>|null $inputs @param Collection<string, SourceRow>|null $sourceRows @return NhaCrossTable */
    private function crossTable(Collection $rows, ShaAccount $account, string $dimension, ?Collection $inputs = null, ?Collection $sourceRows = null, string $rowDimension = 'HF'): array
    {
        $joint = $rows->filter(fn (ShaAccountRow $row): bool => $row->coordinate($rowDimension) !== null && $row->coordinate($dimension) !== null && $row->value !== null);
        $missing = $rows->filter(fn (ShaAccountRow $row): bool => $row->coordinate($rowDimension) === null || $row->coordinate($dimension) === null);
        $findings = [];
        foreach ($missing as $row) {
            $lineage = $row->getAttribute('lineage');
            $lineage = is_array($lineage) ? $lineage : [];
            $location = isset($lineage['exchange_version_id'], $lineage['row'])
                ? "input #{$lineage['exchange_version_id']} row {$lineage['row']}" : "account row #{$row->id}";
            $dimensions = collect([$rowDimension, $dimension])->filter(fn (string $item): bool => $row->coordinate($item) === null)->implode(' and ');
            $findings[] = "{$location}: missing {$dimensions}; amount ".($row->value === null ? 'unavailable' : $this->format(BigDecimal::of((string) $row->value)));
        }
        foreach ($rows as $row) {
            if ($row->value === null && ! $missing->contains($row)) {
                $findings[] = "Account row #{$row->id}: jointly classified amount unavailable.";
            }
            if ($row->getAttribute('coverage_status') === ShaCoverageStatus::Partial) {
                $findings[] = "Account row #{$row->id}: expenditure coverage is partial.";
            }
        }
        if ($account->is_partial) {
            $findings[] = 'The account has partial coverage.';
        }
        foreach ($account->reconciliationChecks->sortByDesc('id')->unique('check_type') as $check) {
            if (! $check instanceof ShaReconciliationCheck) {
                continue;
            }
            $status = $check->getAttribute('status');
            if ($dimension === 'HC' && (
                in_array($check->check_type, ['matrix_HP_HF', 'matrix_HC_HP'], true)
                || ($check->check_type === 'matrix_margin_consistency' && $rows->contains(fn (ShaAccountRow $row): bool => $row->coordinate('HP') === null))
            )) {
                continue;
            }
            if ($rowDimension === 'HC' && (
                in_array($check->check_type, ['matrix_HP_HF', 'matrix_HC_HF'], true)
                || ($check->check_type === 'matrix_margin_consistency' && $rows->contains(fn (ShaAccountRow $row): bool => $row->coordinate('HF') === null))
            )) {
                continue;
            }
            if ($status === ShaReconciliationStatus::Fail || $status === ShaReconciliationStatus::InsufficientData) {
                $findings[] = "Account reconciliation {$check->check_type}: {$status->value}.";
            }
        }
        $rowTable = $this->table($rows, $rowDimension);
        $other = $this->table($rows, $dimension);
        $status = $joint->isEmpty() ? 'Unavailable' : ($rowTable['status'] === 'Ready' && $other['status'] === 'Ready' && $findings === [] ? 'Ready' : 'Partial');
        $groups = [];
        $columns = [];
        $columnTotals = [];
        $details = [];
        foreach ($joint as $row) {
            $rowCoordinate = $row->dimensions->first(fn ($item): bool => $item->classification->dimension === $rowDimension);
            $columnDimension = $row->dimensions->first(fn ($item): bool => $item->classification->dimension === $dimension);
            $rowKey = $rowCoordinate->classification->version.':'.$rowCoordinate->code->code;
            $columnKey = $columnDimension->classification->version.':'.$columnDimension->code->code;
            $groups[$rowKey] ??= ['code' => $rowCoordinate->code->code, 'label' => $rowCoordinate->code->title, 'version' => $rowCoordinate->classification->version, 'cells' => [], 'total' => BigDecimal::zero()];
            $columns[$columnKey] ??= ['code' => $columnDimension->code->code, 'label' => $columnDimension->code->title, 'version' => $columnDimension->classification->version];
            $groups[$rowKey]['cells'][$columnKey] = ($groups[$rowKey]['cells'][$columnKey] ?? BigDecimal::zero())->plus((string) $row->value);
            $groups[$rowKey]['total'] = $groups[$rowKey]['total']->plus((string) $row->value);
            $columnTotals[$columnKey] = ($columnTotals[$columnKey] ?? BigDecimal::zero())->plus((string) $row->value);
        }
        if ($inputs !== null && $sourceRows !== null) {
            foreach ($rows as $row) {
                $rowCoordinate = $row->dimensions->first(fn ($item): bool => $item->classification->dimension === $rowDimension);
                $columnDimension = $row->dimensions->first(fn ($item): bool => $item->classification->dimension === $dimension);
                $lineage = $row->getAttribute('lineage');
                $lineage = is_array($lineage) ? $lineage : [];
                $inputId = $lineage['exchange_version_id'] ?? null;
                $inputRow = $lineage['row'] ?? null;
                $records = $inputs->get($inputId);
                $source = is_array($records) && is_numeric($inputRow) && (int) $inputRow > 0
                    ? ($records[(int) $inputRow - 1]['data'] ?? null) : null;
                $sourceRow = $sourceRows->get($lineage['source_row_id'] ?? '');
                if ($sourceRow instanceof SourceRow) {
                    $source = $sourceRow->only(['source_code', 'source_label', 'payload_locator', 'raw_payload']);
                }
                $details[] = [
                    'code' => ($rowCoordinate?->code->code ?? "Unclassified {$rowDimension}").' / '.($columnDimension?->code->code ?? "Unclassified {$dimension}"),
                    'version' => ($rowCoordinate?->classification->version ?? 'Unavailable').' / '.($columnDimension?->classification->version ?? 'Unavailable'),
                    'location' => is_array($records) && $inputRow !== null ? "input #{$inputId} row {$inputRow}" : ($sourceRow instanceof SourceRow ? "source row {$sourceRow->source_row_id}" : "account row #{$row->id}"),
                    'amount' => $row->value === null ? 'Unavailable' : (string) $row->value,
                    'source' => is_array($source) ? (json_encode($source, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: 'Source detail unavailable') : 'Source detail unavailable',
                ];
            }
        }
        ksort($groups);
        ksort($columns);
        $precision = $this->displaySettings->currencyDecimalPlaces();
        foreach ($rows as $row) {
            if ($row->value === null) {
                continue;
            }
            $fraction = explode('.', rtrim((string) $row->value, '0'))[1] ?? '';
            $precision = max($precision, strlen($fraction));
        }
        $extraPrecision = $precision > $this->displaySettings->currencyDecimalPlaces();
        if ($extraPrecision) {
            $findings[] = 'Underlying cross-table values retain additional decimal places for reconciliation; this page rounds amounts for display.';
        }
        $formatCross = fn (BigDecimal $value): string => (string) $value->toScale($precision);
        foreach ($groups as &$group) {
            $group['total'] = $formatCross($group['total']);
            $group['cells'] = array_map($formatCross, $group['cells']);
        }
        unset($group);
        foreach ($details as &$detail) {
            if ($detail['amount'] !== 'Unavailable') {
                $detail['amount'] = (string) BigDecimal::of($detail['amount'])->toScale($precision, RoundingMode::HalfUp);
            }
        }
        unset($detail);

        $total = $joint->isEmpty() ? null : $formatCross($joint->reduce(fn (BigDecimal $sum, ShaAccountRow $row): BigDecimal => $sum->plus((string) $row->value), BigDecimal::zero()));
        $formattedColumnTotals = array_map($formatCross, $columnTotals);
        if ($rowDimension === 'HC' && $dimension === 'HP' && $total !== null) {
            foreach ($rows->filter(fn (ShaAccountRow $row): bool => $row->value === null && $row->coordinate($rowDimension) !== null && $row->coordinate($dimension) !== null) as $row) {
                $rowKey = $row->coordinateVersion($rowDimension).':'.$row->coordinate($rowDimension);
                $columnKey = $row->coordinateVersion($dimension).':'.$row->coordinate($dimension);
                if (isset($groups[$rowKey])) {
                    $groups[$rowKey]['total'] = 'Unavailable';
                    if (isset($columns[$columnKey])) {
                        $groups[$rowKey]['cells'][$columnKey] = 'Unavailable';
                    }
                }
                if (isset($formattedColumnTotals[$columnKey])) {
                    $formattedColumnTotals[$columnKey] = 'Unavailable';
                }
                $total = 'Unavailable';
            }
        }

        return [
            'status' => $status,
            'reason' => $status === 'Ready'
                ? 'All recorded current expenditure is jointly classified; national completeness is not implied.'
                : ($status === 'Unavailable'
                    ? "No recorded expenditure is classified in both {$rowDimension} and {$dimension}. Add evidence with both classifications to build this table."
                    : "Only rows with both {$rowDimension} and {$dimension} and an amount contribute; missing or ambiguous coverage prevents a complete cross-table. ".$other['reason'].' '.$rowTable['reason']),
            'rows' => $groups,
            'columns' => $columns,
            'column_totals' => $formattedColumnTotals,
            'total' => $total,
            'unclassified' => $missing->isEmpty() || $missing->contains(fn (ShaAccountRow $row): bool => $row->value === null) ? null : $this->total($missing),
            'findings' => $findings,
            'details' => $details,
        ];
    }

    /** @param Collection<int, ShaAccountRow> $rows @return array{status: string, reason: string, rows: array<int, array{code: string, label: string, version: string, amount: string}>, unclassified: ?string} */
    private function table(Collection $rows, string $dimension): array
    {
        if ($rows->isEmpty()) {
            return ['status' => 'Unavailable', 'reason' => 'No current expenditure is recorded for this account.', 'rows' => [], 'unclassified' => null, 'findings' => []];
        }
        $unclassified = $rows->filter(fn (ShaAccountRow $row): bool => $row->coordinate($dimension) === null);
        $missingAmount = $rows->contains(fn (ShaAccountRow $row): bool => $row->value === null);
        $classified = $rows->filter(fn (ShaAccountRow $row): bool => $row->coordinate($dimension) !== null && $row->value !== null);

        $groups = [];
        foreach ($classified as $row) {
            $coordinate = $row->dimensions->first(fn ($item): bool => $item->classification->dimension === $dimension);
            $key = $coordinate->classification->version.':'.$coordinate->code->code;
            if (! isset($groups[$key])) {
                $groups[$key] = ['code' => $coordinate->code->code, 'label' => $coordinate->code->title, 'version' => $coordinate->classification->version, 'amount' => BigDecimal::zero()];
            }
            $groups[$key]['amount'] = $groups[$key]['amount']->plus((string) $row->value);
        }

        $providerDetails = [];
        if ($dimension === 'HP') {
            foreach ($unclassified as $row) {
                $lineage = $row->getAttribute('lineage');
                $lineage = is_array($lineage) ? $lineage : [];
                $location = isset($lineage['exchange_version_id'], $lineage['row'])
                    ? "input #{$lineage['exchange_version_id']} row {$lineage['row']}" : "account row #{$row->id}";
                $issue = $lineage['provider_issue'] ?? null;
                $providerDetails[] = $issue === null
                    ? "{$location}: missing HP code and version"
                    : "{$location}: ".($issue['code'] ?? 'missing code').' / '.($issue['version'] ?? 'missing version')." — {$issue['reason']}";
            }
            $codes = $classified->map(fn (ShaAccountRow $row): string => $row->coordinate('HP'))->unique()->values();
            foreach ($codes as $code) {
                foreach ($codes as $other) {
                    if ($code !== $other && str_starts_with($other, $code.'.')) {
                        $providerDetails[] = "Mixed parent/child provider codes {$code} and {$other}; overlap cannot be determined.";
                    }
                }
            }
            if ($classified->isEmpty()) {
                $providerDetails[] = 'Accounts assembled before provider support must be reassembled to include available provider evidence.';
            }
        }
        $status = $classified->isEmpty() ? 'Unavailable' : ($unclassified->isNotEmpty() || $missingAmount || $providerDetails !== [] ? 'Partial' : 'Ready');

        return [
            'status' => $status,
            'reason' => $status === 'Ready'
                ? 'All recorded current expenditure rows have this classification; national completeness is not implied.'
                : ($status === 'Unavailable'
                    ? "No recorded expenditure has an {$dimension} classification. Add classified source evidence to build this view."
                    : "Some current expenditure lacks an {$dimension} classification or amount, or has ambiguous coverage; shown classified amounts are not a complete {$dimension} total."),
            'rows' => collect($groups)->sortBy('code')->values()->map(fn (array $group): array => [
                ...$group, 'amount' => $this->format($group['amount']),
            ])->all(),
            'unclassified' => $unclassified->isEmpty() || $unclassified->contains(fn (ShaAccountRow $row): bool => $row->value === null)
                ? null : $this->total($unclassified),
            'findings' => $providerDetails,
        ];
    }

    /** @param Collection<int, ShaAccountRow> $rows */
    private function total(Collection $rows): string
    {
        return $this->format($rows->reduce(
            fn (BigDecimal $sum, ShaAccountRow $row): BigDecimal => $row->value === null ? $sum : $sum->plus((string) $row->value),
            BigDecimal::zero(),
        ));
    }

    private function format(BigDecimal $amount): string
    {
        return (string) $amount->toScale($this->displaySettings->currencyDecimalPlaces(), RoundingMode::HalfUp);
    }
}
