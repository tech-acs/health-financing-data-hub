<?php

namespace App\Services;

use App\Models\ExchangeDataset;
use App\Models\ShaAccount;
use App\Models\SourceAuthorizationGrant;
use App\Models\StatisticalReleasePackage;
use Illuminate\Support\Facades\DB;

class ReleaseAuthorizationImpactService
{
    public function flagForReview(SourceAuthorizationGrant $grant): void
    {
        $exchangeIds = ExchangeDataset::query()->select(['id', 'country_code', 'metadata'])->where('country_code', $grant->country_code)->lazyById(100)
            ->filter(fn (ExchangeDataset $dataset): bool => collect($dataset->metadata['access_conditions'] ?? [])
                ->contains(fn (array $condition): bool => ($condition['grant_id'] ?? null) === $grant->id))
            ->pluck('id')->all();
        if ($exchangeIds === []) {
            return;
        }
        $accountIds = ShaAccount::query()->select(['id', 'country_code', 'source_lineage'])->where('country_code', $grant->country_code)->lazyById(100)
            ->filter(fn (ShaAccount $account): bool => collect($account->getAttribute('source_lineage') ?? [])
                ->contains(fn ($lineage): bool => is_array($lineage) && in_array($lineage['exchange_version_id'] ?? null, $exchangeIds, true)))
            ->pluck('id')->all();
        if ($accountIds === []) {
            return;
        }
        foreach (StatisticalReleasePackage::query()->where('country_code', $grant->country_code)
            ->with(['items.derivedIndicator'])->lazyById(100) as $package) {
            $affected = $package->items->contains(function ($item) use ($accountIds): bool {
                if (in_array($item->sha_account_id, $accountIds, true)) {
                    return true;
                }

                return collect($item->derivedIndicator?->getAttribute('dependency_manifest') ?? [])
                    ->contains(fn ($dependency): bool => is_array($dependency) && in_array($dependency['sha_account_id'] ?? null, $accountIds, true));
            });
            if ($affected) {
                $prior = $package->getAttribute('affected_dependencies');
                $prior = is_array($prior) ? $prior : [];
                DB::table($package->getTable())->where('id', $package->id)->update([
                    'is_current' => false,
                    'affected_dependencies' => json_encode([...$prior, ['reason' => 'source_authorization_withdrawn', 'grant_id' => $grant->id, 'account_ids' => $accountIds]], JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
            }
        }
    }
}
