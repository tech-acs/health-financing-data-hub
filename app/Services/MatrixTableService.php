<?php

namespace App\Services;

use App\Enums\PresentationModule;
use App\Models\IchaCode;
use App\Models\ShaAccountRow;
use App\Models\ShaBalancingAdjustment;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MatrixTableService
{
    /** @var array<string, array{row: string, column: string, row_label: string, column_label: string}> */
    private const MATRICES = [
        'hc_hp' => ['row' => 'hc', 'column' => 'hp', 'row_label' => 'Health care function', 'column_label' => 'Health care provider'],
        'hp_hf' => ['row' => 'hp', 'column' => 'hf', 'row_label' => 'Health care provider', 'column_label' => 'Health financing agent'],
        'hc_hf' => ['row' => 'hc', 'column' => 'hf', 'row_label' => 'Health care function', 'column_label' => 'Health financing agent'],
        'fs_hf' => ['row' => 'fs', 'column' => 'hf', 'row_label' => 'Scheme revenue', 'column_label' => 'Health financing agent'],
    ];

    public function __construct(private readonly PresentationEvidenceService $evidence, private readonly PresentationModuleService $modules) {}

    public function grid(?User $user, string $matrix = 'hc_hp'): MatrixGridResult
    {
        $definition = self::MATRICES[$matrix] ?? abort(404, 'The selected matrix is not supported.');
        $release = $this->evidence->resolve($user, PresentationModule::MatrixTables);
        if (! $release->available) {
            return new MatrixGridResult(false, $release->reason, $release->package, [], [], [], $matrix, $definition['row_label'], $definition['column_label']);
        }
        abort_unless($this->modules->matrixViews()[$matrix] ?? false, 404, 'This matrix is not available.');

        $accountIds = collect($release->package?->items)->filter(fn ($item): bool => $item->output_type === 'sha_account' && $item->sha_account_id !== null)->pluck('sha_account_id')->unique()->values();
        $rows = ShaAccountRow::query()->whereIn('sha_account_id', $accountIds)->whereHas('account', fn ($query) => $query->where('country_code', config('health_financing.instance.country_code')))->get();
        $cells = [];
        foreach ($rows->groupBy(fn (ShaAccountRow $row): string => $this->coordinate($row, $definition['row']).'|'.$this->coordinate($row, $definition['column'])) as $key => $group) {
            [$rowCode, $columnCode] = explode('|', $key, 2);
            $cells[$rowCode][$columnCode] = $this->cell($group);
        }
        $columns = $rows->map(fn (ShaAccountRow $row): string => $this->coordinate($row, $definition['column']))->unique()->sort()->values()->all();
        $sourceCells = $cells;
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
                    $cells[$parent][$columnCode] = $this->aggregateCells(array_values($children->all()));
                }
                $parent = $this->parentCode($parent);
            }
        }
        $labels = $this->labels(array_keys($cells), $definition['row']);
        $hierarchy = collect(array_keys($cells))->sort()->map(fn (string $code): array => ['code' => $code, 'label' => $labels[$code] ?? ($code === 'UNAVAILABLE' ? 'Unavailable' : $code), 'parent' => $this->parentCode($code), 'level' => $code === 'UNAVAILABLE' ? 1 : substr_count($code, '.') + 1])->all();

        return new MatrixGridResult(true, null, $release->package, $hierarchy, $columns, $cells, $matrix, $definition['row_label'], $definition['column_label']);
    }

    /** @return array<string, mixed> */
    public function audit(User $user, string $row, string $column, string $matrix = 'hc_hp'): array
    {
        Gate::forUser($user)->authorize('view matrix audit lineage');
        $grid = $this->grid($user, $matrix);
        abort_unless($grid->available, 404, $grid->reason);
        $definition = self::MATRICES[$matrix] ?? abort(404, 'The selected matrix is not supported.');
        $accountIds = collect($grid->package?->items)->filter(fn ($item): bool => $item->output_type === 'sha_account' && $item->sha_account_id !== null)->pluck('sha_account_id');
        $rowValue = $row === 'UNAVAILABLE' ? null : $row;
        $columnValue = $column === 'UNAVAILABLE' ? null : $column;
        $rows = ShaAccountRow::query()->with(['canonicalFact', 'sourceDecision'])->whereIn('sha_account_id', $accountIds)->where(function (Builder $query) use ($definition, $rowValue, $row): void {
            $this->applyCoordinateFilter($query, $definition['row'], $rowValue, $row);
        })->where(function (Builder $query) use ($definition, $columnValue, $column): void {
            $this->applyCoordinateFilter($query, $definition['column'], $columnValue, $column);
        })->get();
        $adjustments = ShaBalancingAdjustment::query()->whereIn('sha_account_id', $rows->pluck('sha_account_id'))->where('status', 'APPROVED')->get();

        return ['value' => $grid->cells[$row][$column]['value'] ?? null, 'coordinates' => [$definition['row'] => $row, $definition['column'] => $column], 'value_type' => $grid->cells[$row][$column]['value_type'] ?? null, 'coverage' => $grid->cells[$row][$column]['coverage'] ?? null, 'release' => $grid->package?->version, 'limitations' => $grid->package?->getAttribute('limitations') ?? [], 'canonical_facts' => $rows->pluck('canonicalFact')->filter()->values()->all(), 'source_decisions' => $rows->pluck('sourceDecision')->filter()->values()->all(), 'balancing_adjustments' => $adjustments->all()];
    }

    public function export(?User $user, string $matrix = 'hc_hp'): StreamedResponse
    {
        $grid = $this->grid($user, $matrix);
        abort_unless($grid->available, 404, $grid->reason);

        return response()->streamDownload(function () use ($grid): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, [$grid->rowLabel, $grid->columnLabel, 'value', 'unit', 'value_type', 'coverage', 'release']);
            foreach ($grid->cells as $row => $cells) {
                foreach ($cells as $column => $cell) {
                    fputcsv($handle, [$row, $column, $cell['value'], $cell['unit'], $cell['value_type'], $cell['coverage'], $grid->package?->version]);
                }
            }
            fclose($handle);
        }, 'matrix-'.$matrix.'.csv', ['Content-Type' => 'text/csv']);
    }

    private function coordinate(ShaAccountRow $row, string $axis): string
    {
        return (string) ($row->getAttribute($axis) ?: 'UNAVAILABLE');
    }

    /** @param array<int, string> $codes @return array<string, string> */
    private function labels(array $codes, string $axis): array
    {
        if ($codes === []) {
            return [];
        }

        return IchaCode::query()->whereIn('code', $codes)->whereHas('classification', fn (Builder $query) => $query->where('dimension', strtoupper($axis)))->pluck('title', 'code')->all();
    }

    private function applyCoordinateFilter(Builder $query, string $axis, ?string $value, string $displayValue): void
    {
        if ($value === null) {
            $query->whereNull($axis);

            return;
        }

        $query->where(function (Builder $coordinateQuery) use ($axis, $value, $displayValue): void {
            $coordinateQuery->where($axis, $value);
            if ($displayValue !== 'UNAVAILABLE') {
                $coordinateQuery->orWhere($axis, 'like', $value.'.%');
            }
        });
    }

    /** @param Collection<int, ShaAccountRow> $group @return array<string, mixed> */
    private function cell(Collection $group): array
    {
        $types = $group->pluck('value_type')->map(fn ($type): string => $type->value)->unique()->values();
        $reportedRows = $group->filter(fn (ShaAccountRow $row): bool => $row->value !== null);

        return ['value' => $reportedRows->isEmpty() ? null : $reportedRows->reduce(fn (?BigDecimal $total, ShaAccountRow $row): BigDecimal => ($total ?? BigDecimal::zero())->plus(BigDecimal::of((string) $row->value)), null)?->toScale(2)->__toString(), 'value_type' => $types->count() === 1 ? $types->first() : 'MIXED', 'coverage' => $group->pluck('coverage_status')->map(fn ($status): string => $status->value)->contains('PARTIAL') ? 'PARTIAL' : 'COMPLETE', 'unit' => (string) ($group->first()->unit ?? 'LOCAL_CURRENCY')];
    }

    /** @param list<array<string, mixed>> $cells @return array<string, mixed> */
    private function aggregateCells(array $cells): array
    {
        $firstCell = $cells[0];

        return ['value' => collect($cells)->pluck('value')->filter()->reduce(fn (BigDecimal $total, string $value): BigDecimal => $total->plus(BigDecimal::of($value)), BigDecimal::zero())->toScale(2)->__toString(), 'value_type' => collect($cells)->pluck('value_type')->unique()->count() === 1 ? $firstCell['value_type'] : 'MIXED', 'coverage' => collect($cells)->pluck('coverage')->contains('PARTIAL') ? 'PARTIAL' : 'COMPLETE', 'unit' => $firstCell['unit']];
    }

    private function parentCode(string $code): ?string
    {
        $position = strrpos($code, '.');

        return $position === false ? null : substr($code, 0, $position);
    }
}
