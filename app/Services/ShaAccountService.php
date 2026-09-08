<?php

namespace App\Services;

use App\Enums\ApprovalWorkStatus;
use App\Enums\ExpenditureType;
use App\Enums\ShaAccountStatus;
use App\Enums\ShaAdjustmentStatus;
use App\Enums\ShaCoverageStatus;
use App\Enums\ShaQualitySeverity;
use App\Enums\ShaReconciliationStatus;
use App\Enums\ShaValueType;
use App\Models\AccountingRound;
use App\Models\AccountingRoundInput;
use App\Models\ApprovalWork;
use App\Models\CanonicalShaFact;
use App\Models\ShaAccount;
use App\Models\ShaAccountQualityFinding;
use App\Models\ShaAccountRow;
use App\Models\ShaBalancingAdjustment;
use App\Models\ShaReconciliationCheck;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ShaAccountService
{
    public function __construct(private readonly ApprovalService $approvalService, private readonly ShaReconciliationService $reconciliationService) {}

    public function assemble(User $analyst, array $attributes): ShaAccount
    {
        $validated = validator($attributes, [
            'period' => ['required', 'string', 'max:50'],
            'geography' => ['required', 'string', 'max:100'],
            'version' => ['required', 'string', 'max:50'],
            'is_partial' => ['nullable', 'boolean'],
            'partial_scope' => ['nullable', 'array'],
            'limitations' => ['nullable', 'string', 'max:5000'],
            'accounting_round_id' => ['nullable', 'integer'],
            'canonical_sha_fact_ids' => ['nullable', 'array', 'min:1'],
            'canonical_sha_fact_ids.*' => ['integer'],
        ])->validate();
        $round = null;
        $inputs = collect();
        if ($validated['accounting_round_id'] ?? null) {
            $round = AccountingRound::query()->where('country_code', config('health_financing.instance.country_code'))->with('periods')->findOrFail($validated['accounting_round_id']);
            if ($round->getRawOriginal('status') !== 'OPEN' || ! $round->periods->contains(fn ($period): bool => $period->label === $validated['period'])) {
                throw ValidationException::withMessages(['accounting_round_id' => 'The selected accounting round must be open and declare the selected period.']);
            }
            $inputs = AccountingRoundInput::query()->with('fact')->where('accounting_round_id', $round->id)->get();
            $facts = isset($validated['canonical_sha_fact_ids'])
                ? CanonicalShaFact::query()
                    ->where('country_code', config('health_financing.instance.country_code'))
                    ->where('period', $validated['period'])
                    ->where('geography', $validated['geography'])
                    ->whereIn('id', $validated['canonical_sha_fact_ids'])
                    ->whereHas('mappingRule', fn ($query) => $query->where('status', 'APPROVED'))
                    ->get()
                : $inputs->pluck('fact')->filter(function (CanonicalShaFact $fact) use ($validated): bool {
                    return $fact->period === $validated['period']
                        && $fact->geography === $validated['geography'];
                });
            if (isset($validated['canonical_sha_fact_ids']) && $facts->count() !== count(array_unique($validated['canonical_sha_fact_ids']))) {
                throw ValidationException::withMessages(['canonical_sha_fact_ids' => 'Every selected fact must belong to this deployment.']);
            }
            if (isset($validated['canonical_sha_fact_ids'])) {
                $inputs = collect();
            }
        } else {
            $facts = CanonicalShaFact::query()
                ->where('country_code', config('health_financing.instance.country_code'))
                ->where('period', $validated['period'])
                ->where('geography', $validated['geography'])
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
        }
        if ($facts->isEmpty()) {
            throw ValidationException::withMessages(['facts' => 'Approved canonical SHA facts are required before account assembly.']);
        }

        $expectedTotal = isset($attributes['expected_total']) ? (float) $attributes['expected_total'] : null;

        return DB::transaction(function () use ($analyst, $validated, $facts, $inputs, $round, $expectedTotal): ShaAccount {
            if ($round !== null && isset($validated['canonical_sha_fact_ids'])) {
                foreach ($facts as $fact) {
                    AccountingRoundInput::firstOrCreate([
                        'accounting_round_id' => $round->id,
                        'canonical_sha_fact_id' => $fact->id,
                    ], [
                        'source_decision_id' => is_numeric(data_get($fact->getAttribute('lineage'), 'source_decision_id')) ? (int) data_get($fact->getAttribute('lineage'), 'source_decision_id') : null,
                        'selected_by_user_id' => $analyst->id,
                    ]);
                }
            }
            $account = ShaAccount::create([
                'account_id' => (string) Str::uuid(),
                'country_code' => config('health_financing.instance.country_code'),
                'accounting_round_id' => $round?->id,
                'period' => $validated['period'],
                'geography' => $validated['geography'],
                'version' => $validated['version'],
                'status' => ShaAccountStatus::Draft,
                'method_version' => 'sha-account-method-v1',
                'created_by_user_id' => $analyst->id,
                'is_partial' => (bool) ($validated['is_partial'] ?? false),
                'partial_scope' => $validated['partial_scope'] ?? null,
                'limitations' => $validated['limitations'] ?? null,
                'source_lineage' => $facts->pluck('lineage')->values()->all(),
                'mapping_lineage' => $facts->pluck('mapping_rule_id')->unique()->values()->all(),
            ]);
            foreach ($facts as $fact) {
                $factExpenditureType = ExpenditureType::tryFrom((string) $fact->getRawOriginal('expenditure_type'));
                if ($factExpenditureType === null) {
                    $legacyDimensions = $fact->getAttribute('icha_dimensions');
                    $factExpenditureType = is_array($legacyDimensions) ? ExpenditureType::tryFrom((string) ($legacyDimensions['expenditure_type'] ?? '')) : null;
                }
                if ($factExpenditureType === null) {
                    throw ValidationException::withMessages(['facts' => 'Every canonical SHA fact must declare CURRENT or CAPITAL expenditure type.']);
                }
                $dimensions = $fact->getAttribute('icha_dimensions');
                $dimensions = is_array($dimensions) ? $dimensions : [];
                $lineage = $fact->getAttribute('lineage');
                $lineage = is_array($lineage) ? $lineage : [];
                $value = $fact->value;
                $coverage = $lineage['coverage_status'] ?? ((float) $value === 0.0 ? ShaCoverageStatus::Zero->value : ShaCoverageStatus::Complete->value);
                ShaAccountRow::create([
                    'sha_account_id' => $account->id,
                    'canonical_sha_fact_id' => $fact->id,
                    'source_decision_id' => $inputs->firstWhere('canonical_sha_fact_id', $fact->id)?->getAttribute('source_decision_id') ?? (is_numeric(data_get($fact->getAttribute('lineage'), 'source_decision_id')) ? (int) data_get($fact->getAttribute('lineage'), 'source_decision_id') : null),
                    'hc' => $this->dimensionCode($dimensions, 'HC', 'health_care_function'),
                    'hp' => $this->dimensionCode($dimensions, 'HP', 'health_care_provider'),
                    'hf' => $this->dimensionCode($dimensions, 'HF', 'health_financing_scheme'),
                    'fs' => $this->dimensionCode($dimensions, 'FS', 'financing_source'),
                    'expenditure_type' => $factExpenditureType,
                    'value' => $value,
                    'unit' => $fact->unit,
                    'value_type' => $this->valueType($lineage),
                    'coverage_status' => ShaCoverageStatus::tryFrom((string) $coverage) ?? ShaCoverageStatus::Complete,
                    'lineage' => $lineage,
                ]);
            }
            $this->reconciliationService->run($account);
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
        $findings = $this->runQualityChecks($account);
        if ($findings->where('severity', ShaQualitySeverity::Critical->value)->isNotEmpty()) {
            throw ValidationException::withMessages(['quality' => 'Critical quality findings must be resolved before review.']);
        }
        $work = ApprovalWork::create([
            'work_type' => 'review',
            'owner_id' => $account->created_by_user_id,
            'country_code' => $account->country_code,
            'subject_type' => $account->getMorphClass(),
            'subject_id' => $account->id,
            'action' => 'approve:review',
            'submitted_by_user_id' => $analyst->id,
        ]);
        $account->update(['status' => ShaAccountStatus::Review, 'approval_work_id' => $work->id, 'reviewer_user_id' => $analyst->id]);

        return $account->refresh();
    }

    public function approveAccount(ShaAccount $account, User $approver): ShaAccount
    {
        if ($account->getRawOriginal('status') !== ShaAccountStatus::Review->value || $account->approval_work_id === null) {
            throw ValidationException::withMessages(['account' => 'Only accounts under review can be approved.']);
        }
        $this->approvalService->check($approver, ['work_id' => $account->approval_work_id, 'action' => 'approve:review']);
        if ($account->qualityFindings()->where('severity', ShaQualitySeverity::Critical->value)->where('resolved', false)->exists()) {
            throw ValidationException::withMessages(['quality' => 'Critical quality findings block approval.']);
        }
        $account->update(['status' => ShaAccountStatus::Approved, 'approver_user_id' => $approver->id, 'decided_at' => now()]);
        $this->approvalService->complete($account->approvalWork, $approver, ApprovalWorkStatus::Approved);

        return $account->refresh();
    }

    public function rejectAccount(ShaAccount $account, User $approver, string $reason): ShaAccount
    {
        if ($account->getRawOriginal('status') !== ShaAccountStatus::Review->value || $account->approval_work_id === null) {
            throw ValidationException::withMessages(['account' => 'Only accounts under review can be rejected.']);
        }
        $this->approvalService->check($approver, ['work_id' => $account->approval_work_id, 'action' => 'approve:review']);
        $account->update(['status' => ShaAccountStatus::Rejected, 'approver_user_id' => $approver->id, 'rejection_reason' => $reason, 'decided_at' => now()]);
        $this->approvalService->complete($account->approvalWork, $approver, ApprovalWorkStatus::Rejected, $reason);

        return $account->refresh();
    }

    public function runQualityChecks(ShaAccount $account): Collection
    {
        $account->qualityFindings()->delete();
        $findings = collect();
        if ($account->rows()->count() === 0) {
            $findings->push($this->finding($account, 'structure_missing_rows', ShaQualitySeverity::Critical, 'The account has no rows.'));
        }
        foreach ($account->rows()->get() as $row) {
            $lineage = $row->getAttribute('lineage');
            $lineage = is_array($lineage) ? $lineage : [];
            foreach (['source_row_id', 'staged_source_id', 'source_checksum', 'mapping_rule_id', 'source_decision_id'] as $key) {
                if (! filled($lineage[$key] ?? null)) {
                    $findings->push($this->finding($account, 'lineage_missing_'.$key, ShaQualitySeverity::Critical, 'Row lineage is missing '.$key.'.'));
                }
            }
            if ($row->getRawOriginal('value_type') === ShaValueType::Unknown->value) {
                $findings->push($this->finding($account, 'unknown_value_type', ShaQualitySeverity::Warning, 'The account contains an unknown value type.'));
            }
        }
        if ($account->reconciliationChecks()->whereIn('status', ['FAIL'])->exists()) {
            $findings->push($this->finding($account, 'reconciliation_failed', ShaQualitySeverity::Critical, 'A reconciliation check has failed.'));
        }
        if ($account->balancingAdjustments()->where('status', ShaAdjustmentStatus::Pending->value)->exists()) {
            $findings->push($this->finding($account, 'adjustment_pending', ShaQualitySeverity::Critical, 'A balancing adjustment is pending approval.'));
        }

        return $findings;
    }

    private function finding(ShaAccount $account, string $code, ShaQualitySeverity $severity, string $message): ShaAccountQualityFinding
    {
        return ShaAccountQualityFinding::create(['sha_account_id' => $account->id, 'code' => $code, 'severity' => $severity, 'message' => $message, 'scope' => ['period' => $account->period, 'geography' => $account->geography], 'details' => []]);
    }

    public function addAdjustment(ShaAccount $account, User $reviewer, array $attributes): ShaBalancingAdjustment
    {
        if ($account->reconciliationChecks()->latest('id')->first()?->getRawOriginal('status') !== ShaReconciliationStatus::Fail->value) {
            throw ValidationException::withMessages(['account' => 'Balancing adjustments are only available when the latest reconciliation check fails.']);
        }

        $validated = validator($attributes, [
            'value' => ['required', 'numeric'],
            'method' => ['required', 'string', 'max:255'],
            'assumptions' => ['required', 'string', 'max:5000'],
            'reliability' => ['required', 'string', 'max:100'],
        ])->validate();
        $adjustment = ShaBalancingAdjustment::create([
            ...$validated,
            'sha_account_id' => $account->id,
            'status' => ShaAdjustmentStatus::Pending,
            'reviewer_user_id' => $reviewer->id,
            'lineage' => ['account_id' => $account->account_id, 'version' => $account->version],
        ]);
        $work = ApprovalWork::create([
            'work_type' => 'review',
            'owner_id' => $account->created_by_user_id,
            'country_code' => $account->country_code,
            'subject_type' => $adjustment->getMorphClass(),
            'subject_id' => $adjustment->id,
            'action' => 'approve:review',
            'submitted_by_user_id' => $reviewer->id,
        ]);
        $adjustment->update(['approval_work_id' => $work->id]);

        return $adjustment->refresh();
    }

    public function approveAdjustment(ShaBalancingAdjustment $adjustment, User $approver): ShaBalancingAdjustment
    {
        if ($adjustment->getRawOriginal('status') !== ShaAdjustmentStatus::Pending->value || $adjustment->approval_work_id === null) {
            throw ValidationException::withMessages(['adjustment' => 'Only pending balancing adjustments can be approved.']);
        }
        app(ApprovalService::class)->check($approver, ['work_id' => $adjustment->approval_work_id, 'action' => 'approve:review']);
        $adjustment->update(['status' => ShaAdjustmentStatus::Approved, 'approver_user_id' => $approver->id, 'approved_at' => now()]);
        $this->approvalService->complete($adjustment->approvalWork, $approver, ApprovalWorkStatus::Approved);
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

    private function dimensionCode(array $dimensions, string $shortCode, string $alias): ?string
    {
        return $dimensions[$shortCode] ?? $dimensions[$alias] ?? null;
    }
}
