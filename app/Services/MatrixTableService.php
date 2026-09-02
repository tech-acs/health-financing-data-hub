<?php

namespace App\Services;

use App\Enums\PresentationModule;
use App\Models\ShaAccountRow;
use App\Models\ShaBalancingAdjustment;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MatrixTableService
{
    public function __construct(private readonly PresentationEvidenceService $evidence) {}

    public function grid(?User $user): MatrixGridResult
    {
        $release = $this->evidence->resolve($user, PresentationModule::MatrixTables);
        if (! $release->available) {
            return new MatrixGridResult(false, $release->reason, $release->package, [], [], []);
        }

        $accountIds = collect($release->package?->items)->filter(fn ($item): bool => $item->output_type === 'sha_account' && $item->sha_account_id !== null)->pluck('sha_account_id')->unique()->values();
        $rows = ShaAccountRow::query()->whereIn('sha_account_id', $accountIds)->whereHas('account', fn ($query) => $query->where('country_code', config('health_financing.instance.country_code')))->get();
        $cells = [];
        foreach ($rows->groupBy(fn (ShaAccountRow $row): string => $row->hc.'|'.$row->hp) as $key => $group) {
            [$hc, $hp] = explode('|', $key, 2);
            $types = $group->pluck('value_type')->map(fn ($type): string => $type->value)->unique()->values();
            $coverage = $group->pluck('coverage_status')->map(fn ($status): string => $status->value)->contains('PARTIAL') ? 'PARTIAL' : 'COMPLETE';
            $reportedRows = $group->filter(fn (ShaAccountRow $row): bool => $row->value !== null);
            $cells[$hc][$hp] = ['value' => $reportedRows->isEmpty() ? null : $reportedRows->reduce(fn (?BigDecimal $total, ShaAccountRow $row): BigDecimal => ($total ?? BigDecimal::zero())->plus(BigDecimal::of((string) $row->value)), null)?->toScale(2)->__toString(), 'value_type' => $types->count() === 1 ? $types->first() : 'MIXED', 'coverage' => $coverage, 'unit' => (string) ($group->first()->unit ?? 'LOCAL_CURRENCY')];
        }

        $columns = $rows->pluck('hp')->filter()->unique()->sort()->values()->all();
        $sourceCells = $cells;
        foreach (array_keys($cells) as $code) {
            $parent = $this->parentCode($code);
            while ($parent !== null) {
                foreach ($columns as $hp) {
                    $children = collect($sourceCells)->filter(fn (array $values, string $child): bool => str_starts_with($child, $parent.'.') && isset($values[$hp]) && $values[$hp]['value'] !== null)->map(fn (array $values): array => $values[$hp]);
                    if ($children->isEmpty()) {
                        continue;
                    }
                    $cells[$parent][$hp] = ['value' => $children->reduce(fn (BigDecimal $total, array $cell): BigDecimal => $total->plus(BigDecimal::of((string) $cell['value'])), BigDecimal::zero())->toScale(2)->__toString(), 'value_type' => $children->pluck('value_type')->unique()->count() === 1 ? $children->pluck('value_type')->first() : 'MIXED', 'coverage' => $children->pluck('coverage')->contains('PARTIAL') ? 'PARTIAL' : 'COMPLETE', 'unit' => $children->pluck('unit')->first()];
                }
                $parent = $this->parentCode($parent);
            }
        }
        $rowCodes = collect(array_keys($cells))->sort()->values();
        $hierarchy = $rowCodes->map(fn (string $code): array => ['code' => $code, 'label' => $code, 'parent' => $this->parentCode($code), 'level' => substr_count($code, '.') + 1])->all();

        return new MatrixGridResult(true, null, $release->package, $hierarchy, $columns, $cells);
    }

    /** @return array<string, mixed> */
    public function audit(User $user, string $hc, string $hp): array
    {
        Gate::forUser($user)->authorize('view matrix audit lineage');
        $grid = $this->grid($user);
        abort_unless($grid->available, 404, $grid->reason);
        $accountIds = collect($grid->package?->items)->filter(fn ($item): bool => $item->output_type === 'sha_account' && $item->sha_account_id !== null)->pluck('sha_account_id');
        $rows = ShaAccountRow::query()->with(['canonicalFact', 'sourceDecision'])->whereIn('sha_account_id', $accountIds)->where('hc', $hc)->where('hp', $hp)->get();

        $adjustments = ShaBalancingAdjustment::query()->whereIn('sha_account_id', $rows->pluck('sha_account_id'))->where('status', 'APPROVED')->get();

        return ['value' => $grid->cells[$hc][$hp]['value'] ?? null, 'coordinates' => ['hc' => $hc, 'hp' => $hp], 'value_type' => $grid->cells[$hc][$hp]['value_type'] ?? null, 'coverage' => $grid->cells[$hc][$hp]['coverage'] ?? null, 'release' => $grid->package?->version, 'limitations' => $grid->package?->getAttribute('limitations') ?? [], 'canonical_facts' => $rows->pluck('canonicalFact')->filter()->values()->all(), 'source_decisions' => $rows->pluck('sourceDecision')->filter()->values()->all(), 'balancing_adjustments' => $adjustments->all()];
    }

    public function export(?User $user): StreamedResponse
    {
        $grid = $this->grid($user);
        abort_unless($grid->available, 404, $grid->reason);

        return response()->streamDownload(function () use ($grid): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['hc', 'hp', 'value', 'unit', 'value_type', 'coverage', 'release']);
            foreach ($grid->cells as $hc => $cells) {
                foreach ($cells as $hp => $cell) {
                    fputcsv($handle, [$hc, $hp, $cell['value'], $cell['unit'], $cell['value_type'], $cell['coverage'], $grid->package?->version]);
                }
            }
            fclose($handle);
        }, 'matrix-tables.csv', ['Content-Type' => 'text/csv']);
    }

    private function parentCode(string $code): ?string
    {
        $position = strrpos($code, '.');

        return $position === false ? null : substr($code, 0, $position);
    }
}
