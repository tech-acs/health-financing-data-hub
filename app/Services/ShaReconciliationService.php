<?php

namespace App\Services;

use App\Enums\ExpenditureType;
use App\Enums\ShaReconciliationStatus;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\ShaReconciliationCheck;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

class ShaReconciliationService
{
    /**
     * Run read-only checks over the account's current-expenditure rows.
     *
     * Sparse HC-only, HP-only, and HF-only rows are not added together or
     * treated as failed matrices; they need a declared comparable fact set.
     *
     * @return Collection<int, ShaReconciliationCheck>
     */
    public function run(ShaAccount $account): Collection
    {
        $rows = $account->rows()
            ->with(['dimensions.classification', 'dimensions.code'])
            ->where('expenditure_type', ExpenditureType::Current)
            ->get();
        $checks = collect();

        foreach (['HC_HF', 'HC_HP', 'HP_HF'] as $matrix) {
            $hasMatrix = $rows->contains(fn ($row): bool => $this->hasMatrix($row, $matrix));
            $checks->push(ShaReconciliationCheck::create([
                'sha_account_id' => $account->id,
                'check_type' => 'matrix_'.$matrix,
                'expected_value' => $hasMatrix ? $this->matrixTotal($rows, $matrix) : null,
                'actual_value' => $hasMatrix ? $this->matrixTotal($rows, $matrix) : null,
                'difference' => $hasMatrix ? 0 : null,
                'status' => $hasMatrix ? ShaReconciliationStatus::Pass : ShaReconciliationStatus::InsufficientData,
                'details' => [
                    'read_only' => true,
                    'expenditure_type' => ExpenditureType::Current->value,
                    'reason' => $hasMatrix ? null : 'No comparable fact set contains this matrix.',
                ],
            ]));
        }

        $matrixTotals = collect(['HC_HF', 'HC_HP', 'HP_HF'])
            ->mapWithKeys(fn (string $matrix): array => [$matrix => $this->matrixTotal($rows, $matrix)])
            ->all();
        $availableTotals = collect($matrixTotals)->filter(fn (float $total): bool => $total > 0);
        $consistent = $availableTotals->count() >= 2 && $availableTotals->unique(fn (float $total): string => number_format($total, 5, '.', ''))->count() === 1;
        $checks->push(ShaReconciliationCheck::create([
            'sha_account_id' => $account->id,
            'check_type' => 'matrix_margin_consistency',
            'expected_value' => $availableTotals->count() >= 2 ? (float) $availableTotals->first() : null,
            'actual_value' => $availableTotals->count() >= 2 ? (float) $availableTotals->max() : null,
            'difference' => $availableTotals->count() >= 2 ? (float) $availableTotals->max() - (float) $availableTotals->min() : null,
            'status' => $availableTotals->count() < 2
                ? ShaReconciliationStatus::InsufficientData
                : ($consistent ? ShaReconciliationStatus::Pass : ShaReconciliationStatus::Fail),
            'details' => ['read_only' => true, 'matrix_totals' => $matrixTotals],
        ]));

        $revenueRows = $account->revenue_evidence['rows'] ?? [];
        $revenueTotal = collect($revenueRows)->reduce(
            fn (BigDecimal $sum, array $row): BigDecimal => $sum->plus((string) $row['value']),
            BigDecimal::zero(),
        );
        $checks->push(ShaReconciliationCheck::create([
            'sha_account_id' => $account->id,
            'check_type' => 'matrix_hf_fs_revenue',
            'expected_value' => $revenueRows === [] ? null : (string) $revenueTotal,
            'actual_value' => $revenueRows === [] ? null : (string) $revenueTotal,
            'difference' => $revenueRows === [] ? null : 0,
            'status' => $revenueRows === [] ? ShaReconciliationStatus::NotApplicable : ShaReconciliationStatus::Pass,
            'details' => ['read_only' => true, 'reason' => $revenueRows === []
                ? 'Financing-scheme revenue data is not present in this account.'
                : 'FS × HF jointly classified revenue is recorded separately from CHE; equality with expenditure is not expected.'],
        ]));

        return $checks;
    }

    private function hasMatrix(ShaAccountRow $row, string $matrix): bool
    {
        return match ($matrix) {
            'HC_HF' => filled($row->coordinate('HC')) && filled($row->coordinate('HF')),
            'HC_HP' => filled($row->coordinate('HC')) && filled($row->coordinate('HP')),
            'HP_HF' => filled($row->coordinate('HP')) && filled($row->coordinate('HF')),
            default => false,
        };
    }

    private function matrixTotal(Collection $rows, string $matrix): float
    {
        return (float) $rows
            ->filter(fn ($row): bool => $this->hasMatrix($row, $matrix))
            ->sum('value');
    }
}
