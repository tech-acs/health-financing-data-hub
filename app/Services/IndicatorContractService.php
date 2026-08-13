<?php

namespace App\Services;

use App\Enums\IndicatorContractStatus;
use App\Enums\ReferenceInputDataType;
use App\Enums\ReferenceInputStatus;
use App\Enums\ShaAccountStatus;
use App\Models\ApprovalWork;
use App\Models\IndicatorContract;
use App\Models\IndicatorContractDependency;
use App\Models\ReferenceInput;
use App\Models\ShaAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class IndicatorContractService
{
    public function __construct(private readonly ApprovalService $approvalService) {}

    /**
     * @return array<string, array<string, string>>
     */
    public function candidateDefinitions(): array
    {
        return [
            'CHE_GDP' => ['title' => 'Current health expenditure as % of GDP', 'domain' => 'Fiscal space', 'unit' => 'PERCENT'],
            'GGHE_GGE' => ['title' => 'Government health expenditure as % of government expenditure', 'domain' => 'Fiscal space', 'unit' => 'PERCENT'],
            'CHE_PC' => ['title' => 'Current health expenditure per capita', 'domain' => 'Fiscal space', 'unit' => 'USD_PER_CAPITA'],
            'OOP_CHE' => ['title' => 'Out-of-pocket expenditure as % of current health expenditure', 'domain' => 'Financial protection', 'unit' => 'PERCENT'],
            'BUDGET_EXECUTION' => ['title' => 'Budget execution', 'domain' => 'Efficiency', 'unit' => 'PERCENT'],
            'WORKFORCE_POPULATION' => ['title' => 'Health workforce per population', 'domain' => 'Resilience', 'unit' => 'PER_1000'],
            'PREPAREDNESS_SPENDING' => ['title' => 'Emergency preparedness spending', 'domain' => 'Resilience', 'unit' => 'CURRENCY'],
        ];
    }

    /** @param array<string, mixed> $attributes */
    public function createReferenceInput(User $steward, array $attributes): ReferenceInput
    {
        Gate::forUser($steward)->authorize('registerReferenceInput', IndicatorContract::class);
        $validated = validator($attributes, [
            'series_key' => ['required', 'string', 'max:150'], 'label' => ['required', 'string', 'max:255'],
            'source_name' => ['required', 'string', 'max:255'], 'source_path' => ['required', 'string', 'max:500'],
            'vintage' => ['required', 'string', 'max:100'], 'period' => ['required', 'string', 'max:100'],
            'value' => ['required', 'numeric'], 'unit' => ['required', 'string', 'max:100'],
            'currency_basis' => ['nullable', 'string', 'max:100'], 'data_type' => ['required', 'string'],
            'checksum' => ['required', 'string', 'max:128'], 'lineage' => ['required', 'array', 'min:1'],
            'approval_context' => ['required', 'array', 'min:1'], 'version' => ['required', 'string', 'max:50'],
        ])->validate();
        ReferenceInputDataType::from($validated['data_type']);

        return ReferenceInput::create([...$validated, 'reference_id' => (string) Str::uuid(), 'country_code' => config('health_financing.instance.country_code'), 'status' => ReferenceInputStatus::Draft, 'created_by_user_id' => $steward->id, 'release_context' => '2026.2']);
    }

    public function submitReferenceForReview(ReferenceInput $input, User $steward): ReferenceInput
    {
        Gate::forUser($steward)->authorize('viewAny', IndicatorContract::class);
        if ($input->country_code !== config('health_financing.instance.country_code') || $input->getRawOriginal('status') !== ReferenceInputStatus::Draft->value) {
            throw ValidationException::withMessages(['reference' => 'Only Ethiopia-scoped draft reference inputs can be submitted.']);
        }
        $work = ApprovalWork::create(['work_type' => 'reference', 'owner_id' => $input->created_by_user_id, 'country_code' => $input->country_code, 'release_context' => $input->release_context]);
        $input->update(['status' => ReferenceInputStatus::Review, 'approval_work_id' => $work->id, 'reviewer_user_id' => $steward->id]);

        return $input->refresh();
    }

    public function approveReferenceInput(ReferenceInput $input, User $approver): ReferenceInput
    {
        if ($input->getRawOriginal('status') !== ReferenceInputStatus::Review->value || $input->approval_work_id === null) {
            throw ValidationException::withMessages(['reference' => 'Only reference inputs under review can be approved.']);
        }
        $this->approvalService->check($approver, ['work_id' => $input->approval_work_id, 'action' => 'approve:reference']);
        $input->update(['status' => ReferenceInputStatus::Approved, 'approver_user_id' => $approver->id, 'approved_at' => now()]);

        return $input->refresh();
    }

    /** @param array<string, mixed> $attributes @param array<int, array{type: string, id: int, role: string}> $dependencies */
    public function createContract(User $steward, array $attributes, array $dependencies): IndicatorContract
    {
        Gate::forUser($steward)->authorize('create', IndicatorContract::class);
        $validated = validator($attributes, [
            'code' => ['required', 'string', Rule::in(array_keys($this->candidateDefinitions()))], 'version' => ['required', 'string', 'max:50'], 'title' => ['required', 'string', 'max:255'],
            'domain' => ['required', 'string', 'max:100'], 'definition' => ['required', 'string', 'max:5000'], 'numerator' => ['required', 'string', 'max:5000'],
            'denominator' => ['required', 'string', 'max:5000'], 'unit' => ['required', 'string', 'max:100'], 'period' => ['required', 'string', 'max:100'],
            'source_path' => ['required', 'string', 'max:500'], 'calculation_method' => ['required', 'string', 'max:5000'],
            'quality_rules' => ['required', 'array', 'min:1'], 'limitations' => ['nullable', 'array'], 'supersedes_id' => ['nullable', 'integer'],
        ])->validate();
        $this->assertDependenciesBelongToEthiopia($dependencies);
        if ($validated['supersedes_id'] ?? null) {
            $superseded = IndicatorContract::query()->where('country_code', config('health_financing.instance.country_code'))->find($validated['supersedes_id']);
            if ($superseded === null || $superseded->code !== $validated['code']) {
                throw ValidationException::withMessages(['supersedes_id' => 'A superseded contract must be an Ethiopia-scoped version of the same indicator code.']);
            }
        }

        return DB::transaction(function () use ($steward, $validated, $dependencies): IndicatorContract {
            $contract = IndicatorContract::create([...$validated, 'contract_id' => (string) Str::uuid(), 'country_code' => config('health_financing.instance.country_code'), 'status' => IndicatorContractStatus::Draft, 'created_by_user_id' => $steward->id, 'release_context' => '2026.2']);
            foreach ($dependencies as $dependency) {
                if ($dependency['type'] === 'sha_account') {
                    $target = ShaAccount::query()->findOrFail($dependency['id']);
                    $targetId = $target->id;
                    $version = $target->version;
                    $countryCode = $target->country_code;
                    $referenceId = null;
                } else {
                    $target = ReferenceInput::query()->findOrFail($dependency['id']);
                    $targetId = $target->id;
                    $version = $target->version;
                    $countryCode = $target->country_code;
                    $referenceId = $targetId;
                }
                IndicatorContractDependency::create(['indicator_contract_id' => $contract->id, 'sha_account_id' => $dependency['type'] === 'sha_account' ? $targetId : null, 'reference_input_id' => $referenceId, 'dependency_type' => $dependency['type'], 'dependency_role' => $dependency['role'], 'version_snapshot' => $version, 'required' => true, 'lineage' => ['pinned' => true, 'country_code' => $countryCode]]);
            }

            return $contract->load('dependencies');
        });
    }

    public function submitContractForReview(IndicatorContract $contract, User $steward): IndicatorContract
    {
        Gate::forUser($steward)->authorize('update', $contract);
        if ($contract->getRawOriginal('status') !== IndicatorContractStatus::Draft->value) {
            throw ValidationException::withMessages(['contract' => 'Only draft indicator contracts can be submitted for review.']);
        }
        if ($contract->dependencies()->count() === 0) {
            throw ValidationException::withMessages(['dependencies' => 'An indicator contract requires at least one pinned dependency.']);
        }
        $work = ApprovalWork::create(['work_type' => 'indicator', 'owner_id' => $contract->created_by_user_id, 'country_code' => $contract->country_code, 'release_context' => $contract->release_context]);
        $contract->update(['status' => IndicatorContractStatus::Review, 'approval_work_id' => $work->id, 'reviewer_user_id' => $steward->id]);

        return $contract->refresh();
    }

    public function approveContract(IndicatorContract $contract, User $approver): IndicatorContract
    {
        if ($contract->getRawOriginal('status') !== IndicatorContractStatus::Review->value || $contract->approval_work_id === null) {
            throw ValidationException::withMessages(['contract' => 'Only indicator contracts under review can be approved.']);
        }
        $this->approvalService->check($approver, ['work_id' => $contract->approval_work_id, 'action' => 'approve:indicator']);
        $dependencies = $contract->dependencies()->with(['shaAccount', 'referenceInput'])->get();
        $hasIneligibleDependency = false;
        foreach ($dependencies as $dependency) {
            if (! $dependency instanceof IndicatorContractDependency || ! $this->dependencyIsEligible($dependency)) {
                $hasIneligibleDependency = true;
                break;
            }
        }
        if ($dependencies->isEmpty() || $hasIneligibleDependency) {
            throw ValidationException::withMessages(['dependencies' => 'Every contract dependency must be an approved, Ethiopia-scoped, version-matched SHA account or reference input.']);
        }
        $contract->update(['status' => IndicatorContractStatus::Approved, 'approver_user_id' => $approver->id, 'decided_at' => now()]);

        return $contract->refresh();
    }

    public function retireContract(IndicatorContract $contract, User $steward): IndicatorContract
    {
        Gate::forUser($steward)->authorize('update', $contract);
        if ($contract->getRawOriginal('status') !== IndicatorContractStatus::Approved->value) {
            throw ValidationException::withMessages(['contract' => 'Only approved contracts can be retired.']);
        }
        $contract->update(['status' => IndicatorContractStatus::Retired, 'retired_at' => now()]);

        return $contract->refresh();
    }

    /** @param array<int, array{type: string, id: int, role: string}> $dependencies */
    private function assertDependenciesBelongToEthiopia(array $dependencies): void
    {
        if ($dependencies === []) {
            throw ValidationException::withMessages(['dependencies' => 'Select at least one SHA account or reference input dependency.']);
        }
        foreach ($dependencies as $dependency) {
            if (! in_array($dependency['type'], ['sha_account', 'reference_input'], true) || ! in_array($dependency['role'], ['numerator', 'denominator', 'reference', 'quality'], true)) {
                throw ValidationException::withMessages(['dependencies' => 'Dependency type and role are invalid.']);
            }
            $countryCode = $dependency['type'] === 'sha_account'
                ? ShaAccount::query()->whereKey($dependency['id'])->value('country_code')
                : ReferenceInput::query()->whereKey($dependency['id'])->value('country_code');
            if ($countryCode !== config('health_financing.instance.country_code')) {
                throw ValidationException::withMessages(['dependencies' => 'Every dependency must be Ethiopia-scoped.']);
            }
        }
    }

    private function dependencyIsEligible(IndicatorContractDependency $dependency): bool
    {
        if ($dependency->dependency_type === 'sha_account') {
            return $dependency->shaAccount !== null && $dependency->shaAccount->getAttribute('country_code') === config('health_financing.instance.country_code') && $dependency->shaAccount->getRawOriginal('status') === ShaAccountStatus::Approved->value && $dependency->shaAccount->getAttribute('version') === $dependency->version_snapshot;
        }

        return $dependency->referenceInput !== null && $dependency->referenceInput->getAttribute('country_code') === config('health_financing.instance.country_code') && $dependency->referenceInput->getRawOriginal('status') === ReferenceInputStatus::Approved->value && $dependency->referenceInput->getAttribute('version') === $dependency->version_snapshot;
    }
}
