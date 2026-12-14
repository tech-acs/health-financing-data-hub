<?php

namespace App\Services;

use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * @phpstan-type NhaTable array{status: string, reason: string, rows: array<int, array{code: string, label: string, version: string, amount: string}>, unclassified: ?string}
 * @phpstan-type NhaResult array{account: ShaAccount, currency: ?string, che: ?string, capital: ?string, hc: NhaTable, hf: NhaTable}
 */
class NhaAccountResultService
{
    /** @return NhaResult */
    public function result(ShaAccount $account): array
    {
        $account->loadMissing(['accountingRound', 'rows.dimensions.classification', 'rows.dimensions.code', 'qualityFindings']);
        $current = $account->rows->where('expenditure_type', 'CURRENT');
        $capital = $account->rows->where('expenditure_type', 'CAPITAL');

        return [
            'account' => $account,
            'currency' => $account->rows->first()?->unit,
            'che' => $current->isEmpty() || $current->contains(fn (ShaAccountRow $row): bool => $row->value === null) ? null : $this->total($current),
            'capital' => $capital->isEmpty() || $capital->contains(fn (ShaAccountRow $row): bool => $row->value === null) ? null : $this->total($capital),
            'hc' => $this->table($current, 'HC'),
            'hf' => $this->table($current, 'HF'),
        ];
    }

    /** @param Collection<int, ShaAccountRow> $rows @return array{status: string, reason: string, rows: array<int, array{code: string, label: string, version: string, amount: string}>, unclassified: ?string} */
    private function table(Collection $rows, string $dimension): array
    {
        if ($rows->isEmpty()) {
            return ['status' => 'Unavailable', 'reason' => 'No current expenditure is recorded for this account.', 'rows' => [], 'unclassified' => null];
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

        $status = $classified->isEmpty() ? 'Unavailable' : ($unclassified->isNotEmpty() || $missingAmount ? 'Partial' : 'Ready');

        return [
            'status' => $status,
            'reason' => $status === 'Ready'
                ? 'All recorded current expenditure rows have this classification; national completeness is not implied.'
                : "Some current expenditure lacks an {$dimension} classification or amount; shown classified amounts are not a complete {$dimension} total.",
            'rows' => collect($groups)->sortBy('code')->values()->map(fn (array $group): array => [
                ...$group, 'amount' => $this->format($group['amount']),
            ])->all(),
            'unclassified' => $unclassified->isEmpty() || $unclassified->contains(fn (ShaAccountRow $row): bool => $row->value === null)
                ? null : $this->total($unclassified),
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
        return (string) $amount->toScale((int) config('health_financing.display.currency_decimal_places', 2), RoundingMode::HalfUp);
    }
}
