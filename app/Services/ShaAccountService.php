<?php

namespace App\Services;

use App\Enums\ShaAccountStatus;
use App\Enums\ShaAdjustmentStatus;
use App\Enums\ShaCoverageStatus;
use App\Enums\ShaReconciliationStatus;
use App\Enums\ShaValueType;
use App\Models\ApprovalWork;
use App\Models\CanonicalShaFact;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\ShaBalancingAdjustment;
use App\Models\ShaReconciliationCheck;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ShaAccountService
{
    public function assemble(User $analyst, array $attributes): ShaAccount
    {
        $validated = validator($attributes, [
            'period' => ['required', 'string', 'max:50'],
            'geography' => ['required', 'string', 'max:100'],
            'grain' => ['required', 'string', 'max:100'],
            'version' => ['required', 'string', 'max:50'],
        ])->validate();
        $facts = CanonicalShaFact::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('period', $validated['period'])
            ->where('geography', $validated['geography'])
            ->where('grain', $validated['grain'])
            ->whereHas('mappingRule', function ($query) use ($validated): void {
                $period = CarbonImmutable::createFromFormat('Y', substr($validated['period'], 0, 4));
                $query->where('status', 'APPROVED')
                    ->where(function ($query) use ($period): void {
                        $query->whereNull('effective_from')->orWhere('effective_from', '<=', $period->startOfYear());
                    })
                    ->where(function ($query) use ($period): void {
                        $query->whereNull('effective_until')->orWhere('effective_until', '>=', $period->endOfYear());
                    });
            })
            ->get();
        if ($facts->isEmpty()) {
            throw ValidationException::withMessages(['facts' => 'Approved canonical SHA facts are required before account assembly.']);
        }

        $expectedTotal = isset($attributes['expected_total']) ? (float) $attributes['expected_total'] : null;

        return DB::transaction(function () use ($analyst, $validated, $facts, $expectedTotal): ShaAccount {
            $account = ShaAccount::create([
                'account_id' => (string) Str::uuid(),
                'country_code' => config('health_financing.instance.country_code'),
                'period' => $validated['period'],
                'geography' => $validated['geography'],
                'grain' => $validated['grain'],
                'version' => $validated['version'],
                'status' => ShaAccountStatus::Draft,
                'method_version' => 'sha-account-method-v1',
                'created_by_user_id' => $analyst->id,
                'source_lineage' => $facts->pluck('lineage')->values()->all(),
                'mapping_lineage' => $facts->pluck('mapping_rule_id')->unique()->values()->all(),
            ]);
            foreach ($facts as $fact) {
                $dimensions = $fact->getAttribute('icha_dimensions');
                $dimensions = is_array($dimensions) ? $dimensions : [];
                $lineage = $fact->getAttribute('lineage');
                $lineage = is_array($lineage) ? $lineage : [];
                $value = $fact->value;
                $coverage = $lineage['coverage_status'] ?? ((float) $value === 0.0 ? ShaCoverageStatus::Zero->value : ShaCoverageStatus::Complete->value);
                ShaAccountRow::create([
                    'sha_account_id' => $account->id,
                    'canonical_sha_fact_id' => $fact->id,
                    'hc' => $dimensions['health_care_function'] ?? null,
                    'hp' => $dimensions['health_care_provider'] ?? null,
                    'hf' => $dimensions['health_financing_scheme'] ?? null,
                    'fs' => $dimensions['financing_source'] ?? null,
                    'expenditure_type' => $dimensions['expenditure_type'] ?? 'CURRENT',
                    'value' => $value,
                    'unit' => $fact->unit,
                    'value_type' => $this->valueType($lineage),
                    'coverage_status' => ShaCoverageStatus::tryFrom((string) $coverage) ?? ShaCoverageStatus::Complete,
                    'lineage' => $lineage,
                ]);
            }
            $this->reconcile($account, $expectedTotal);

            return $account->load(['rows', 'reconciliationChecks']);
        });
    }

    public function reconcile(ShaAccount $account, ?float $expectedValue = null): ShaReconciliationCheck
    {
        $reported = (float) $account->rows()->sum('value');
        $adjustments = (float) $account->balancingAdjustments()->where('status', ShaAdjustmentStatus::Approved->value)->sum('value');
        $expected = $expectedValue ?? $reported + $adjustments;
        $difference = $reported + $adjustments - $expected;

        return ShaReconciliationCheck::create([
            'sha_account_id' => $account->id,
            'check_type' => 'account_total_consistency',
            'expected_value' => $expected,
            'actual_value' => $reported + $adjustments,
            'difference' => $difference,
            'status' => abs($difference) < 0.00001 ? ShaReconciliationStatus::Pass : ShaReconciliationStatus::Fail,
            'details' => ['read_only' => true, 'adjustments_included' => $adjustments],
        ]);
    }

    public function submitForReview(ShaAccount $account, User $analyst): ShaAccount
    {
        if ($account->getRawOriginal('status') !== ShaAccountStatus::Draft->value) {
            throw ValidationException::withMessages(['account' => 'Only draft accounts can be submitted for review.']);
        }
        $account->update(['status' => ShaAccountStatus::Review]);

        return $account->refresh();
    }

    public function addAdjustment(ShaAccount $account, User $reviewer, array $attributes): ShaBalancingAdjustment
    {
        $validated = validator($attributes, [
            'value' => ['required', 'numeric'],
            'method' => ['required', 'string', 'max:255'],
            'assumptions' => ['required', 'string', 'max:5000'],
            'reliability' => ['required', 'string', 'max:100'],
        ])->validate();
        $work = ApprovalWork::create(['work_type' => 'review', 'owner_id' => $account->created_by_user_id, 'country_code' => $account->country_code, 'release_context' => $account->version]);

        return ShaBalancingAdjustment::create([
            ...$validated,
            'sha_account_id' => $account->id,
            'status' => ShaAdjustmentStatus::Pending,
            'reviewer_user_id' => $reviewer->id,
            'approval_work_id' => $work->id,
            'lineage' => ['account_id' => $account->account_id, 'version' => $account->version],
        ]);
    }

    public function approveAdjustment(ShaBalancingAdjustment $adjustment, User $approver): ShaBalancingAdjustment
    {
        if ($adjustment->getRawOriginal('status') !== ShaAdjustmentStatus::Pending->value || $adjustment->approval_work_id === null) {
            throw ValidationException::withMessages(['adjustment' => 'Only pending balancing adjustments can be approved.']);
        }
        app(ApprovalService::class)->check($approver, ['work_id' => $adjustment->approval_work_id, 'action' => 'approve:review']);
        $adjustment->update(['status' => ShaAdjustmentStatus::Approved, 'approver_user_id' => $approver->id, 'approved_at' => now()]);
        $lineage = $adjustment->getAttribute('lineage');
        $lineage = is_array($lineage) ? $lineage : [];
        ShaAccountRow::create([
            'sha_account_id' => $adjustment->sha_account_id,
            'canonical_sha_fact_id' => null,
            'sha_balancing_adjustment_id' => $adjustment->id,
            'expenditure_type' => 'CURRENT',
            'value' => $adjustment->value,
            'unit' => 'ETB',
            'value_type' => ShaValueType::Estimated,
            'coverage_status' => ShaCoverageStatus::Partial,
            'lineage' => $lineage + ['adjustment_id' => $adjustment->id, 'method' => $adjustment->method],
        ]);

        return $adjustment->refresh();
    }

    private function valueType(array $lineage): ShaValueType
    {
        return ShaValueType::tryFrom((string) ($lineage['value_type'] ?? '')) ?? ShaValueType::Reported;
    }
}
