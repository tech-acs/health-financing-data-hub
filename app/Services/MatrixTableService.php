<?php

namespace App\Services;

use App\Enums\CurrencyBasis;
use App\Enums\PresentationModule;
use App\Enums\ShaCoverageStatus;
use App\Enums\ShaValueType;
use App\Models\AccountingRound;
use App\Models\IchaCode;
use App\Models\ReferenceInput;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\ShaAccountRowDimension;
use App\Models\ShaBalancingAdjustment;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Spatie\SimpleExcel\SimpleExcelWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MatrixTableService
{
    public function __construct(private readonly PresentationEvidenceService $evidence, private readonly PresentationModuleService $modules, private readonly ReleaseOutputService $outputs, private readonly DisplaySettings $displaySettings) {}

    public function grid(?User $user, string $matrix = 'hc_hp', string $valuation = 'local', ?string $releaseVersion = null, ?string $diseaseCode = null): MatrixGridResult
    {
        $definition = $this->definition($matrix);
        abort_unless(in_array($valuation, ['local', 'usd', 'che_percent', 'gdp_percent'], true), 404, 'The selected valuation is not supported.');
        $displayPrecision = in_array($valuation, ['local', 'usd'], true) ? $this->displaySettings->currencyDecimalPlaces() : (int) config('health_financing.display.decimal_places', 3);
        $release = $this->evidence->resolve($user, PresentationModule::MatrixTables, $releaseVersion);
        if (! $release->available) {
            return new MatrixGridResult(false, $release->reason, $release->package, [], [], [], $matrix, $definition['row_label'], $definition['column_label'], $valuation, [], [], $displayPrecision);
        }
        if (($this->modules->matrixViews()[$matrix] ?? true) === false) {
            return new MatrixGridResult(false, 'This matrix is not available for publication.', $release->package, [], [], [], $matrix, $definition['row_label'], $definition['column_label'], $valuation, [], [], $displayPrecision);
        }

        $accountIds = collect($release->package?->items)->filter(fn (mixed $item): bool => $item->output_type === 'sha_account' && $item->sha_account_id !== null)->pluck('sha_account_id')->unique()->values();
        if ($accountIds->isEmpty()) {
            return new MatrixGridResult(false, 'The selected release contains no released SHA accounts for this matrix.', $release->package, [], [], [], $matrix, $definition['row_label'], $definition['column_label'], $valuation, [], [], $displayPrecision);
        }
        $rows = ShaAccountRow::query()
            ->with(['account.accountingRound', 'dimensions.classification', 'dimensions.code'])
            ->whereIn('sha_account_id', $accountIds)
            ->when($diseaseCode !== null, fn ($query) => $query->whereHas('dimensions', fn ($query) => $query->whereHas('classification', fn ($query) => $query->where('dimension', 'DIS'))->whereHas('code', fn ($query) => $query->where('code', $diseaseCode))))
            ->whereHas('account', fn ($query) => $query->where('country_code', config('health_financing.instance.country_code')))
            ->get();
        $preparedRows = $rows->map(fn (ShaAccountRow $row): array => ['row' => $row, ...$this->valueFor($row, $valuation, $release->package, $rows)]);
        $dependencies = $preparedRows->pluck('dependency')->filter()->unique(fn (array $dependency): string => ($dependency['id'] ?? '').':'.($dependency['version'] ?? ''))->values()->all();
        $unavailableReasons = $preparedRows->pluck('reason')->filter()->unique()->values()->all();
        $cells = [];
        foreach ($preparedRows->groupBy(fn (array $entry): string => $this->coordinate($entry['row'], $definition['row']).'|'.$this->coordinate($entry['row'], $definition['column'])) as $key => $group) {
            [$rowCode, $columnCode] = explode('|', $key, 2);
            $cells[$rowCode][$columnCode] = $this->cell($group, $displayPrecision);
        }
        $columns = $preparedRows->map(fn (array $entry): string => $this->coordinate($entry['row'], $definition['column']))->unique()->sort()->values()->all();
        $sourceCells = $cells;
        $sourceColumns = $columns;
        foreach (array_keys($cells) as $rowCode) {
            if ($rowCode === 'UNAVAILABLE') {
                continue;
            }
            $parent = $this->parentCode($rowCode);
            while ($parent !== null) {
                foreach ($columns as $columnCode) {
                    $children = collect($sourceCells)->filter(fn (array $values, string $child): bool => str_starts_with($child, $parent.'.') && isset($values[$columnCode]) && $values[$columnCode]['value'] !== null)->map(fn (array $values): array => $values[$columnCode]);
                    if ($children->isEmpty()) {
                        continue;
                    }
                    $cells[$parent][$columnCode] = $this->aggregateCells(array_values($children->all()), $displayPrecision);
                }
                $parent = $this->parentCode($parent);
            }
        }
        foreach ($sourceColumns as $columnCode) {
            $parent = $this->parentCode($columnCode);
            while ($parent !== null) {
                foreach (array_keys($cells) as $rowCode) {
                    $children = collect($cells[$rowCode])->filter(fn (array $cell, string $child): bool => ($child === $parent || str_starts_with($child, $parent.'.')) && $cell['underlying_value'] !== null);
                    if ($children->isNotEmpty()) {
                        $cells[$rowCode][$parent] = $this->aggregateCells(array_values($children->all()), $displayPrecision);
                    }
                }
                $parent = $this->parentCode($parent);
            }
        }
        $columns = collect([...$columns, ...collect($sourceColumns)->flatMap(function (string $column): array {
            $parents = [];
            while (($column = $this->parentCode($column)) !== null) {
                $parents[] = $column;
            }

            return $parents;
        })->all()])->unique()->sort()->values()->all();
        $labels = $this->labels(array_keys($cells), $definition['row'], $rows);
        $hierarchy = collect(array_keys($cells))->sort()->map(fn (string $code): array => ['code' => $code, 'label' => $labels[$code] ?? ($code === 'UNAVAILABLE' ? 'Unavailable' : $code), 'parent' => $this->parentCode($code), 'level' => $code === 'UNAVAILABLE' ? 1 : substr_count($code, '.') + 1])->all();

        return new MatrixGridResult(true, null, $release->package, $hierarchy, $columns, $cells, $matrix, $definition['row_label'], $definition['column_label'], $valuation, $dependencies, $unavailableReasons, $displayPrecision, $this->labels($columns, $definition['column'], $rows));
    }

    /** @return array<string, mixed> */
    public function audit(User $user, string $row, string $column, string $matrix = 'hc_hp', string $valuation = 'local', ?string $releaseVersion = null): array
    {
        Gate::forUser($user)->authorize('view:matrix-audit-lineage');
        $grid = $this->grid($user, $matrix, $valuation, $releaseVersion);
        abort_unless($grid->available, 404, $grid->reason);
        $definition = $this->definition($matrix);
        $accountIds = collect($grid->package?->items)->filter(fn (mixed $item): bool => $item->output_type === 'sha_account' && $item->sha_account_id !== null)->pluck('sha_account_id');
        $rowValue = $row === 'UNAVAILABLE' ? null : $row;
        $columnValue = $column === 'UNAVAILABLE' ? null : $column;
        $rows = ShaAccountRow::query()->with(['canonicalFact', 'sourceDecision', 'dimensions.classification', 'dimensions.code'])->whereIn('sha_account_id', $accountIds)->where(function (Builder $query) use ($definition, $rowValue, $row): void {
            $this->applyCoordinateFilter($query, $definition['row'], $rowValue, $row);
        })->where(function (Builder $query) use ($definition, $columnValue, $column): void {
            $this->applyCoordinateFilter($query, $definition['column'], $columnValue, $column);
        })->get();
        $adjustments = ShaBalancingAdjustment::query()->whereIn('sha_account_id', $rows->pluck('sha_account_id'))->where('status', 'APPROVED')->get();

        $cell = $grid->cells[$row][$column] ?? [];

        return ['value' => $cell['value'] ?? null, 'underlying_value' => $cell['underlying_value'] ?? null, 'valuation' => $valuation, 'unit' => $cell['unit'] ?? null, 'dependencies' => $cell['dependencies'] ?? [], 'unavailable_reasons' => $cell['unavailable_reasons'] ?? [], 'coordinates' => [$definition['row'] => $row, $definition['column'] => $column], 'value_type' => $cell['value_type'] ?? null, 'coverage' => $cell['coverage'] ?? null, 'release' => $grid->package?->version, 'limitations' => $grid->package?->getAttribute('limitations') ?? [], 'canonical_facts' => $rows->pluck('canonicalFact')->filter()->values()->all(), 'source_decisions' => $rows->pluck('sourceDecision')->filter()->values()->all(), 'balancing_adjustments' => $adjustments->all()];
    }

    public function export(?User $user, string $matrix = 'hc_hp', string $valuation = 'local', ?string $releaseVersion = null, int $hierarchyDepth = 99, ?string $diseaseCode = null): StreamedResponse
    {
        $grid = $this->grid($user, $matrix, $valuation, $releaseVersion, $diseaseCode);
        abort_unless($grid->available, 404, $grid->reason);
        abort_unless($grid->package !== null && $this->outputs->canPresent($grid->package, 'export'), 403, 'Source authorization no longer permits this export.');

        return response()->streamDownload(function () use ($grid, $hierarchyDepth, $diseaseCode): void {
            $path = tempnam(sys_get_temp_dir(), 'matrix-').'.xlsx';
            $writer = SimpleExcelWriter::create($path);
            $writer->addRow(['Row code', 'Row label', 'Column code', 'Column label', 'Value', 'Underlying value', 'Unit', 'Valuation', 'Value type', 'Coverage', 'Release', 'Dependencies', 'Unavailable reasons', 'Disease']);
            $writer->addRow(['METADATA', 'Matrix: '.$grid->rowLabel.' by '.$grid->columnLabel, 'Period: '.($grid->package->reference_period ?? 'Not stated'), 'Scope: '.json_encode($grid->package->scope), null, null, null, 'Valuation: '.$grid->valuation, null, 'Balance status: '.json_encode($grid->package->quality_assessment), 'Release: '.($grid->package->version ?? 'Not stated'), 'Provenance: '.json_encode($grid->package->provenance), 'Limitations: '.json_encode($grid->package->limitations), $diseaseCode ?? 'Unscoped SHA rows']);
            $rowLabels = collect($grid->rows)->pluck('label', 'code')->all();
            $columnLabels = $grid->columnLabels;
            foreach ($grid->cells as $row => $cells) {
                if (($grid->rows[array_search($row, array_column($grid->rows, 'code'), true)]['level'] ?? 1) > $hierarchyDepth) {
                    continue;
                }
                foreach ($cells as $column => $cell) {
                    if (substr_count($column, '.') + 1 > $hierarchyDepth) {
                        continue;
                    }
                    $label = $rowLabels[$row] ?? collect($grid->rows)->firstWhere('code', $row)['label'] ?? $row;
                    $writer->addRow([$row, $label, $column, $columnLabels[$column] ?? $column, $cell['value'], $cell['underlying_value'], $cell['unit'], $grid->valuation, $cell['value_type'], $cell['coverage'], $grid->package->version, json_encode($cell['dependencies'], JSON_THROW_ON_ERROR), implode(' ', $cell['unavailable_reasons']), $diseaseCode]);
                }
            }
            $writer->close();
            readfile($path);
            unlink($path);
        }, 'matrix-'.$matrix.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    private function coordinate(ShaAccountRow $row, string $axis): string
    {
        return (string) ($row->coordinate($axis) ?: 'UNAVAILABLE');
    }

    /** @return array<string, string> */
    public function availableAxes(?User $user, ?string $releaseVersion = null): array
    {
        $release = $this->evidence->resolve($user, PresentationModule::MatrixTables, $releaseVersion);
        if (! $release->available) {
            return [];
        }

        $accountIds = collect($release->package?->items)
            ->filter(fn (mixed $item): bool => $item->output_type === 'sha_account' && $item->sha_account_id !== null)
            ->pluck('sha_account_id');

        return ShaAccountRowDimension::query()
            ->with('classification')
            ->whereHas('row', fn (Builder $query) => $query->whereIn('sha_account_id', $accountIds))
            ->get()
            ->pluck('classification')
            ->filter()
            ->unique('dimension')
            ->sortBy('sort_order')
            ->mapWithKeys(fn (mixed $classification): array => [strtolower($classification->dimension) => $classification->title])
            ->all();
    }

    /** @return array{row: string, column: string, row_label: string, column_label: string} */
    private function definition(string $matrix): array
    {
        if (preg_match('/^([a-z]+)_([a-z]+)$/', $matrix, $matches) !== 1) {
            abort(404, 'The selected matrix is not supported.');
        }

        $axes = collect([$matches[1], $matches[2]])
            ->mapWithKeys(fn (string $axis): array => [$axis => IchaCode::query()
                ->whereHas('classification', fn (Builder $query) => $query->where('dimension', strtoupper($axis))->where('verification_status', 'VERIFIED'))
                ->with('classification')
                ->first()?->classification?->title]);
        if ($axes->contains(null)) {
            abort(404, 'The selected matrix is not supported.');
        }

        return ['row' => $matches[1], 'column' => $matches[2], 'row_label' => $axes[$matches[1]], 'column_label' => $axes[$matches[2]]];
    }

    /** @param array<int, string> $codes @return array<string, string> */
    private function labels(array $codes, string $axis, Collection $rows): array
    {
        if ($codes === []) {
            return [];
        }

        $classificationIds = $rows
            ->flatMap(fn (ShaAccountRow $row): Collection => $row->dimensions)
            ->filter(fn (ShaAccountRowDimension $dimension): bool => $dimension->classification->dimension === strtoupper($axis))
            ->pluck('icha_classification_id')
            ->unique();

        return IchaCode::query()->whereIn('icha_classification_id', $classificationIds)->whereIn('code', $codes)->pluck('title', 'code')->all();
    }

    private function applyCoordinateFilter(Builder $query, string $axis, ?string $value, string $displayValue): void
    {
        if ($value === null) {
            $query->whereDoesntHave('dimensions', fn (Builder $dimensionQuery) => $dimensionQuery->whereHas('classification', fn (Builder $classificationQuery) => $classificationQuery->where('dimension', strtoupper($axis))));

            return;
        }

        $query->where(function (Builder $coordinateQuery) use ($axis, $value, $displayValue): void {
            $coordinateQuery->whereHas('dimensions', function (Builder $dimensionQuery) use ($axis, $value, $displayValue): void {
                $dimensionQuery->whereHas('classification', fn (Builder $classificationQuery) => $classificationQuery->where('dimension', strtoupper($axis)))
                    ->whereHas('code', function (Builder $codeQuery) use ($value, $displayValue): void {
                        $codeQuery->where('code', $value);
                        if ($displayValue !== 'UNAVAILABLE') {
                            $codeQuery->orWhere('code', 'like', $value.'.%');
                        }
                    });
            });
        });
    }

    /** @return array<string, mixed> */
    private function cell(Collection $group, int $precision): array
    {
        $types = $group->map(fn (array $entry): string => $this->valueType($entry['row']))->unique()->values();
        $reportedRows = $group->filter(fn (array $entry): bool => $entry['value'] !== null);

        $value = $reportedRows->isEmpty() ? null : $reportedRows->reduce(fn (?BigDecimal $total, array $entry): BigDecimal => ($total ?? BigDecimal::zero())->plus($entry['value']), null);

        return ['value' => $value?->toScale($precision, RoundingMode::HalfUp)->__toString(), 'underlying_value' => $value?->__toString(), 'value_type' => $types->count() === 1 ? $types->first() : 'MIXED', 'coverage' => $group->map(fn (array $entry): string => $this->coverageStatus($entry['row']))->contains('PARTIAL') ? 'PARTIAL' : 'COMPLETE', 'unit' => (string) $group->first()['unit'], 'dependencies' => $group->pluck('dependency')->filter()->unique(fn (array $dependency): string => json_encode($dependency))->values()->all(), 'unavailable_reasons' => $group->pluck('reason')->filter()->unique()->values()->all()];
    }

    /** @param list<array<string, mixed>> $cells @return array<string, mixed> */
    private function aggregateCells(array $cells, int $precision): array
    {
        $firstCell = $cells[0];

        $underlyingValue = collect($cells)->pluck('underlying_value')->filter()->reduce(fn (BigDecimal $total, string $value): BigDecimal => $total->plus(BigDecimal::of($value)), BigDecimal::zero());

        return ['value' => $underlyingValue->toScale($precision, RoundingMode::HalfUp)->__toString(), 'underlying_value' => $underlyingValue->__toString(), 'value_type' => collect($cells)->pluck('value_type')->unique()->count() === 1 ? $firstCell['value_type'] : 'MIXED', 'coverage' => collect($cells)->pluck('coverage')->contains('PARTIAL') ? 'PARTIAL' : 'COMPLETE', 'unit' => $firstCell['unit'], 'dependencies' => collect($cells)->pluck('dependencies')->flatten(1)->unique(fn (array $dependency): string => json_encode($dependency))->values()->all(), 'unavailable_reasons' => collect($cells)->pluck('unavailable_reasons')->flatten()->unique()->values()->all()];
    }

    /** @return array{value: ?BigDecimal, unit: string, dependency: ?array<string, mixed>, reason: ?string} */
    private function valueFor(ShaAccountRow $row, string $valuation, ?StatisticalReleasePackage $package, Collection $allRows): array
    {
        $account = $row->getRelationValue('account');
        $account = $account instanceof ShaAccount ? $account : null;
        if ($row->value === null) {
            return ['value' => null, 'unit' => (string) ($row->unit ?? 'LOCAL_CURRENCY'), 'dependency' => null, 'reason' => 'A released matrix row has no value.'];
        }
        $localValue = BigDecimal::of((string) $row->value);
        if ($valuation === 'local') {
            $round = $account?->getRelationValue('accountingRound');
            $currencyBasisValue = $round instanceof AccountingRound ? $round->getAttribute('currency_basis') : null;
            $currencyBasis = $currencyBasisValue instanceof CurrencyBasis ? $currencyBasisValue->value : (is_string($currencyBasisValue) ? $currencyBasisValue : null);

            return ['value' => $localValue, 'unit' => (string) ($row->unit ?? 'LOCAL_CURRENCY'), 'dependency' => ['type' => 'sha_account', 'id' => $row->sha_account_id, 'version' => $account?->version, 'currency_basis' => $currencyBasis], 'reason' => null];
        }
        $period = $account === null ? '' : (string) $account->period;
        if ($valuation === 'che_percent') {
            $currencyBasis = $this->currencyBasis($account);
            $denominator = $allRows->filter(function (ShaAccountRow $candidate) use ($period, $currencyBasis): bool {
                $candidateAccount = $candidate->getRelationValue('account');

                return $candidateAccount instanceof ShaAccount && $candidateAccount->period === $period && $this->currencyBasis($candidateAccount) === $currencyBasis && $candidate->expenditure_type === 'CURRENT' && $candidate->value !== null;
            })->reduce(fn (BigDecimal $total, ShaAccountRow $candidate): BigDecimal => $total->plus(BigDecimal::of((string) $candidate->value)), BigDecimal::zero());
            if ($denominator->isZero()) {
                return ['value' => null, 'unit' => '%CHE', 'dependency' => null, 'reason' => 'The released current-expenditure denominator is unavailable or zero for period '.$period.'.'];
            }

            return ['value' => $localValue->dividedBy($denominator, 12, RoundingMode::HalfUp)->multipliedBy('100'), 'unit' => '%CHE', 'dependency' => ['type' => 'sha_account', 'period' => $period, 'basis' => 'CURRENT expenditure'], 'reason' => null];
        }
        $currency = CountryCatalog::currency(config('health_financing.instance.country_code')) ?? 'ETB';
        $series = $valuation === 'usd' ? 'FX_USD_'.$currency : 'GDP_CURRENT_'.$currency;
        $reference = $this->referenceInput($package, $series, $period);
        if ($reference === null) {
            $label = $valuation === 'usd' ? 'USD exchange rate' : 'GDP denominator';

            return ['value' => null, 'unit' => $valuation === 'usd' ? 'USD' : '%GDP', 'dependency' => null, 'reason' => 'An approved release-linked '.$label.' is unavailable for period '.$period.'.'];
        }
        if (($valuation === 'usd' && (! str_ends_with(strtoupper((string) $reference->unit), '_PER_USD') || blank($reference->currency_basis))) || ($valuation === 'gdp_percent' && (strtoupper((string) $reference->unit) !== strtoupper($currency) || strtolower((string) $reference->currency_basis) !== 'current prices'))) {
            return ['value' => null, 'unit' => $valuation === 'usd' ? 'USD' : '%GDP', 'dependency' => null, 'reason' => 'The approved release-linked '.$series.' input has an incompatible unit for period '.$period.'.'];
        }
        $referenceValue = BigDecimal::of((string) $reference->value);
        if ($referenceValue->isZero()) {
            return ['value' => null, 'unit' => $valuation === 'usd' ? 'USD' : '%GDP', 'dependency' => null, 'reason' => 'The approved release-linked '.$series.' input is zero for period '.$period.'.'];
        }

        return ['value' => $valuation === 'usd' ? $localValue->dividedBy($referenceValue, 12, RoundingMode::HalfUp) : $localValue->dividedBy($referenceValue, 12, RoundingMode::HalfUp)->multipliedBy('100'), 'unit' => $valuation === 'usd' ? 'USD' : '%GDP', 'dependency' => ['type' => 'reference_input', 'id' => $reference->id, 'series_key' => $reference->series_key, 'version' => $reference->version, 'period' => $reference->period, 'unit' => $reference->unit, 'currency_basis' => $reference->currency_basis], 'reason' => null];
    }

    private function referenceInput(?StatisticalReleasePackage $package, string $series, string $period): ?ReferenceInput
    {
        $manifestAttribute = $package?->getAttribute('dependency_manifest');
        $manifest = is_array($manifestAttribute) ? $manifestAttribute : [];
        $entry = collect($manifest)->first(fn (mixed $item): bool => is_array($item) && ($item['type'] ?? null) === 'reference_input' && ($item['series_key'] ?? null) === $series && (string) ($item['period'] ?? '') === $period);
        if (! is_array($entry)) {
            return null;
        }

        return ReferenceInput::query()->where('country_code', config('health_financing.instance.country_code'))->where('series_key', $series)->where('period', $period)->where('status', 'APPROVED')->where('version', $entry['version'] ?? '')->whereKey($entry['id'] ?? 0)->first();
    }

    private function valueType(ShaAccountRow $row): string
    {
        $valueType = $row->getAttribute('value_type');

        return $valueType instanceof ShaValueType ? $valueType->value : (string) $valueType;
    }

    private function currencyBasis(?ShaAccount $account): ?string
    {
        $round = $account?->getRelationValue('accountingRound');
        $basis = $round instanceof AccountingRound ? $round->getAttribute('currency_basis') : null;

        return $basis instanceof CurrencyBasis ? $basis->value : (is_string($basis) ? $basis : null);
    }

    private function coverageStatus(ShaAccountRow $row): string
    {
        $coverageStatus = $row->getAttribute('coverage_status');

        return $coverageStatus instanceof ShaCoverageStatus ? $coverageStatus->value : (string) $coverageStatus;
    }

    private function parentCode(string $code): ?string
    {
        $position = strrpos($code, '.');

        return $position === false ? null : substr($code, 0, $position);
    }
}
