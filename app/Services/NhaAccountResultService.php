<?php

namespace App\Services;

use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * @phpstan-type NhaTable array{status: string, reason: string, rows: array<int, array{code: string, label: string, version: string, amount: string}>, unclassified: ?string}
 * @phpstan-type NhaResult array{account: ShaAccount, currency: ?string, che: ?string, capital: ?string, hc: NhaTable, hf: NhaTable, hp: NhaTable, hf_hp: array<string, mixed>}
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
            'hp' => $this->table($current, 'HP'),
            'hf_hp' => $this->crossTable($current),
        ];
    }

    /** @param Collection<int, ShaAccountRow> $rows @return array<string, mixed> */
    private function crossTable(Collection $rows): array
    {
        $joint = $rows->filter(fn (ShaAccountRow $row): bool => $row->coordinate('HF') !== null && $row->coordinate('HP') !== null && $row->value !== null);
        $missing = $rows->filter(fn (ShaAccountRow $row): bool => $row->coordinate('HF') === null || $row->coordinate('HP') === null);
        $findings = [];
        foreach ($missing as $row) {
            $lineage = $row->getAttribute('lineage');
            $lineage = is_array($lineage) ? $lineage : [];
            $location = isset($lineage['exchange_version_id'], $lineage['row'])
                ? "input #{$lineage['exchange_version_id']} row {$lineage['row']}" : "account row #{$row->id}";
            $dimensions = collect(['HF', 'HP'])->filter(fn (string $dimension): bool => $row->coordinate($dimension) === null)->implode(' and ');
            $findings[] = "{$location}: missing {$dimensions}; amount ".($row->value === null ? 'unavailable' : $this->format(BigDecimal::of((string) $row->value)));
        }
        $hf = $this->table($rows, 'HF');
        $hp = $this->table($rows, 'HP');
        $status = $joint->isEmpty() ? 'Unavailable' : ($hf['status'] === 'Ready' && $hp['status'] === 'Ready' ? 'Ready' : 'Partial');
        $groups = [];
        $columns = [];
        $columnTotals = [];
        foreach ($joint as $row) {
            $h = $row->dimensions->first(fn ($item): bool => $item->classification->dimension === 'HF');
            $p = $row->dimensions->first(fn ($item): bool => $item->classification->dimension === 'HP');
            $hk = $h->classification->version.':'.$h->code->code;
            $pk = $p->classification->version.':'.$p->code->code;
            $groups[$hk] ??= ['code' => $h->code->code, 'label' => $h->code->title, 'version' => $h->classification->version, 'cells' => [], 'total' => BigDecimal::zero()];
            $columns[$pk] ??= ['code' => $p->code->code, 'label' => $p->code->title, 'version' => $p->classification->version];
            $groups[$hk]['cells'][$pk] = ($groups[$hk]['cells'][$pk] ?? BigDecimal::zero())->plus((string) $row->value);
            $groups[$hk]['total'] = $groups[$hk]['total']->plus((string) $row->value);
            $columnTotals[$pk] = ($columnTotals[$pk] ?? BigDecimal::zero())->plus((string) $row->value);
        }
        ksort($groups);
        ksort($columns);
        foreach ($groups as &$group) {
            $group['total'] = $this->format($group['total']);
            $group['cells'] = array_map(fn (BigDecimal $value): string => $this->format($value), $group['cells']);
        }
        unset($group);

        return [
            'status' => $status,
            'reason' => $status === 'Ready'
                ? 'All recorded current expenditure is jointly classified; national completeness is not implied.'
                : 'Only rows with both HF and HP and an amount contribute; missing or ambiguous coverage prevents a complete cross-table. '.$hp['reason'].' '.$hf['reason'],
            'rows' => $groups,
            'columns' => $columns,
            'column_totals' => array_map(fn (BigDecimal $value): string => $this->format($value), $columnTotals),
            'total' => $joint->isEmpty() ? null : $this->total($joint),
            'unclassified' => $missing->isEmpty() || $missing->contains(fn (ShaAccountRow $row): bool => $row->value === null) ? null : $this->total($missing),
            'findings' => $findings,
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
                : "Some current expenditure lacks an {$dimension} classification or amount, or has ambiguous coverage; shown classified amounts are not a complete {$dimension} total.".($providerDetails === [] ? '' : ' '.implode(' ', $providerDetails)),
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
