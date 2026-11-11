<?php

namespace App\Services;

use App\Models\ExchangeDataset;
use App\Models\ShaAccount;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceAuthorizationWithdrawal;
use App\Models\SourceRow;
use App\Models\StagedSource;
use App\Models\StatisticalReleasePackage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ReleaseAuthorizationImpactService
{
    public function flagAccountForReview(ShaAccount $account): void
    {
        foreach ($account->getAttribute('source_lineage') ?? [] as $lineage) {
            if (! is_array($lineage)) {
                continue;
            }
            if (isset($lineage['exchange_version_id'])) {
                $dataset = ExchangeDataset::query()->where('country_code', $account->country_code)->find($lineage['exchange_version_id']);
                $grantIds = collect($dataset?->metadata['access_conditions'] ?? [])->pluck('grant_id');
            } elseif (isset($lineage['staged_source_id'])) {
                $grantIds = StagedSource::query()->where('country_code', $account->country_code)
                    ->where('staged_source_id', $lineage['staged_source_id'])->pluck('source_authorization_grant_id');
            } else {
                continue;
            }
            foreach (SourceAuthorizationGrant::query()->where('country_code', $account->country_code)->whereIn('id', $grantIds)->get() as $grant) {
                $this->flagForReview($grant);
            }
        }
    }

    public function flagForReview(SourceAuthorizationGrant $grant): void
    {
        $withdrawals = SourceAuthorizationWithdrawal::query()->where('source_authorization_grant_id', $grant->id)
            ->where('country_code', $grant->country_code)->get();
        $restricted = function (array $scope) use ($grant, $withdrawals): bool {
            if ($grant->getRawOriginal('status') !== 'ACTIVE'
                || CarbonImmutable::parse($grant->effective_from)->isFuture()
                || ($grant->effective_until !== null && CarbonImmutable::parse($grant->effective_until)->isPast())) {
                return true;
            }

            return $withdrawals->contains(fn (SourceAuthorizationWithdrawal $withdrawal): bool => in_array($scope['concept'] ?? null, [$withdrawal->concept], true)
                && in_array($scope['period'] ?? null, [$withdrawal->period], true)
                && in_array($scope['geography'] ?? null, [$withdrawal->geography], true)
                && array_intersect($withdrawal->getAttribute('operations'), ['access', 'reuse', 'publication', 'retention']) !== []);
        };
        $exchangeIds = ExchangeDataset::query()->select(['id', 'country_code', 'metadata'])->where('country_code', $grant->country_code)->lazyById(100)
            ->filter(fn (ExchangeDataset $dataset): bool => collect($dataset->metadata['access_conditions'] ?? [])
                ->contains(fn (array $condition): bool => ($condition['grant_id'] ?? null) === $grant->id && $restricted($condition['scope'] ?? [])))
            ->pluck('id')->all();
        $legacySourceIds = StagedSource::query()->select(['id', 'staged_source_id', 'source_authorization_grant_id', 'country_code'])
            ->where('country_code', $grant->country_code)->where('source_authorization_grant_id', $grant->id)->pluck('staged_source_id')->all();
        $accountIds = ShaAccount::query()->select(['id', 'country_code', 'source_lineage'])->where('country_code', $grant->country_code)->lazyById(100)
            ->filter(fn (ShaAccount $account): bool => collect($account->getAttribute('source_lineage') ?? [])
                ->contains(fn ($lineage): bool => is_array($lineage) && in_array($lineage['exchange_version_id'] ?? null, $exchangeIds, true))
                || ($legacySourceIds !== [] && collect($account->getAttribute('source_lineage') ?? [])
                    ->contains(function ($lineage) use ($grant, $legacySourceIds, $restricted): bool {
                        if (! is_array($lineage) || ! in_array($lineage['staged_source_id'] ?? null, $legacySourceIds, true)) {
                            return false;
                        }
                        $row = SourceRow::query()->withoutGlobalScope('retention')->where('country_code', $grant->country_code)
                            ->where('source_row_id', $lineage['source_row_id'] ?? null)->first();

                        return $row !== null && $restricted($row->only(['concept', 'period', 'geography']));
                    })))
            ->pluck('id')->all();
        if ($accountIds === []) {
            return;
        }
        foreach (StatisticalReleasePackage::query()->where('country_code', $grant->country_code)
            ->with(['items.derivedIndicator'])->lazyById(100) as $package) {
            $packageAccountIds = $package->items->flatMap(fn ($item): array => [
                $item->sha_account_id,
                ...collect($item->derivedIndicator?->getAttribute('dependency_manifest') ?? [])->pluck('sha_account_id')->all(),
            ])->filter(fn ($id): bool => in_array($id, $accountIds, true))->unique()->values()->all();
            if ($packageAccountIds !== []) {
                $prior = $package->getAttribute('affected_dependencies');
                $prior = is_array($prior) ? $prior : [];
                if (collect($prior)->contains(fn ($item): bool => is_array($item) && ($item['reason'] ?? null) === 'source_authorization_withdrawn' && ($item['grant_id'] ?? null) === $grant->id && ($item['account_ids'] ?? []) === $packageAccountIds)) {
                    continue;
                }
                DB::table($package->getTable())->where('id', $package->id)->update([
                    'is_current' => false,
                    'affected_dependencies' => json_encode([...$prior, ['reason' => 'source_authorization_withdrawn', 'grant_id' => $grant->id, 'account_ids' => $packageAccountIds]], JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
            }
        }
    }
}
