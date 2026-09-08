<?php

namespace App\Services;

use App\Enums\ApprovalWorkStatus;
use App\Enums\IndicatorContractStatus;
use App\Enums\ReferenceInputDataType;
use App\Enums\ReferenceInputStatus;
use App\Enums\ShaAccountStatus;
use App\Models\ApprovalWork;
use App\Models\DiseaseClassification;
use App\Models\DiseaseCode;
use App\Models\IndicatorContract;
use App\Models\IndicatorContractDependency;
use App\Models\IndicatorContractPreset;
use App\Models\ReferenceInput;
use App\Models\ShaAccount;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class IndicatorContractService
{
    public function __construct(private readonly ApprovalService $approvalService) {}

    /**
     * @return array<string, array<string, mixed>>
     */
    public function candidateDefinitions(): array
    {
        $availableDependencies = $this->availableDependencies();

        return $this->presets()
            ->mapWithKeys(function (IndicatorContractPreset $preset) use ($availableDependencies): array {
                return [$preset->code => [
                    ...$preset->only(['title', 'domain', 'unit', 'dependency_requirements']),
                    'readiness' => $this->readinessFor($preset, $availableDependencies),
                ]];
            })
            ->all();
    }

    /**
     * @return array{ready: bool, missing: array<int, string>, sha_account_ids: array<int, int>, reference_input_id: ?int}
     */
    public function presetReadiness(IndicatorContractPreset $preset): array
    {
        return $this->readinessFor($preset, $this->availableDependencies());
    }

    /**
     * @param  array{sha_account_ids: array<int, int>, reference_input_id: ?int}  $availableDependencies
     * @return array{ready: bool, missing: array<int, string>, sha_account_ids: array<int, int>, reference_input_id: ?int}
     */
    private function readinessFor(IndicatorContractPreset $preset, array $availableDependencies): array
    {
        $approvedShaAccountIds = $availableDependencies['sha_account_ids'];
        $approvedReferenceInputId = $availableDependencies['reference_input_id'];
        $missing = [];
        $shaAccountIds = [];
        $requirements = $preset->getAttribute('dependency_requirements');

        if (is_string($requirements)) {
            $requirements = json_decode($requirements, true);
        }

        if (! is_array($requirements)) {
            return [
                'ready' => false,
                'missing' => ['valid dependency requirements'],
                'sha_account_ids' => [],
                'reference_input_id' => null,
            ];
        }

        foreach ($requirements as $requirement) {
            if (! is_array($requirement)) {
                continue;
            }

            $type = $requirement['type'] ?? '';
            $label = $requirement['label'] ?? 'the required dependency';

            if ($type === 'sha_account') {
                $candidateId = $approvedShaAccountIds[count($shaAccountIds)] ?? null;
                if ($candidateId === null) {
                    $missing[] = $label;
                } else {
                    $shaAccountIds[] = $candidateId;
                }
            } elseif ($type === 'reference_input') {
                if ($approvedReferenceInputId === null) {
                    $missing[] = $label;
                }
            } elseif ($type === 'authorized_evidence_path') {
                $missing[] = $label;
            }
        }

        return [
            'ready' => $missing === [],
            'missing' => $missing,
            'sha_account_ids' => $shaAccountIds,
            'reference_input_id' => $approvedReferenceInputId,
        ];
    }

    /**
     * @return array{sha_account_ids: array<int, int>, reference_input_id: ?int}
     */
    private function availableDependencies(): array
    {
        $approvedShaAccountIds = ShaAccount::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', ShaAccountStatus::Approved)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
        $approvedReferenceInputId = ReferenceInput::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', ReferenceInputStatus::Approved)
            ->oldest('id')
            ->value('id');

        return [
            'sha_account_ids' => $approvedShaAccountIds,
            'reference_input_id' => $approvedReferenceInputId !== null ? (int) $approvedReferenceInputId : null,
        ];
    }

    /** @param array<string, mixed> $attributes */
    public function createReferenceInput(User $steward, array $attributes): ReferenceInput
    {
        Gate::forUser($steward)->authorize('registerReferenceInput', IndicatorContract::class);
        $validated = validator($attributes, [
            'series_key' => ['required', Rule::in(config('health_financing.indicators.reference_series_keys', []))], 'label' => ['required', 'string', 'max:255'],
            'source_name' => ['required', 'string', 'max:255'], 'source_path' => ['required', 'url', 'max:500'],
            'vintage' => ['required', 'string', 'max:100'], 'period' => ['required', 'string', 'max:100'],
            'value' => ['required', 'numeric'], 'unit' => ['required', Rule::in(config('health_financing.indicators.reference_units', []))],
            'currency_basis' => ['nullable', 'string', 'max:100'], 'data_type' => ['required', 'string'],
            'lineage' => ['required', 'array', 'min:1'],
            'approval_context' => ['required', 'array', 'min:1'], 'version' => ['required', 'string', 'max:50'],
        ])->validate();
        ReferenceInputDataType::from($validated['data_type']);

        return ReferenceInput::create([...$validated, 'reference_id' => (string) Str::uuid(), 'country_code' => config('health_financing.instance.country_code'), 'status' => ReferenceInputStatus::Draft, 'created_by_user_id' => $steward->id]);
    }

    public function submitReferenceForReview(ReferenceInput $input, User $steward): ReferenceInput
    {
        Gate::forUser($steward)->authorize('viewAny', IndicatorContract::class);
        if ($input->country_code !== config('health_financing.instance.country_code') || $input->getRawOriginal('status') !== ReferenceInputStatus::Draft->value) {
            throw ValidationException::withMessages(['reference' => 'Only Ethiopia-scoped draft reference inputs can be submitted.']);
        }
        $work = ApprovalWork::create([
            'work_type' => 'reference',
            'owner_id' => $input->created_by_user_id,
            'country_code' => $input->country_code,
            'subject_type' => $input->getMorphClass(),
            'subject_id' => $input->id,
            'action' => 'approve:reference',
            'submitted_by_user_id' => $steward->id,
        ]);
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
        $this->approvalService->complete($input->approvalWork, $approver, ApprovalWorkStatus::Approved);

        return $input->refresh();
    }

    /** @param array<string, mixed> $attributes @param array<int, array{type: string, id: int, role: string}> $dependencies */
    public function createContract(User $steward, array $attributes, array $dependencies): IndicatorContract
    {
        Gate::forUser($steward)->authorize('create', IndicatorContract::class);
        $validated = validator($attributes, [
            'code' => ['required', 'string', Rule::in(array_keys($this->candidateDefinitions()))], 'version' => ['required', 'string', 'max:50'], 'title' => ['required', 'string', 'max:255'],
            'domain' => ['required', 'string', 'max:100'], 'definition' => ['required', 'string', 'max:5000'], 'numerator' => ['required', 'string', 'max:5000'],
            'denominator' => ['required', 'string', 'max:5000'], 'unit' => ['required', Rule::in(config('health_financing.indicators.units', []))], 'period' => ['required', 'string', 'max:100'],
            'source_path' => ['required', 'string', 'max:500'], 'calculation_method' => ['required', 'string', 'max:5000'],
            'quality_rules' => ['required', 'array', 'min:1'], 'limitations' => ['nullable', 'array'], 'supersedes_id' => ['nullable', 'integer'],
            'disease_applicability' => ['nullable', Rule::in(['none', 'specific'])],
            'disease_classification_version' => ['nullable', 'string', 'max:50'],
            'disease_aggregation' => ['nullable', Rule::in(['sum', 'average', 'non_additive'])],
            'disease_scope' => ['nullable', 'array'], 'disease_scope.*' => ['string', 'max:50'],
            'geography_applicability' => ['nullable', Rule::in(['national_only', 'regional', 'national_and_regional'])],
            'geography_levels' => ['nullable', 'array'], 'geography_levels.*' => [Rule::in(['region', 'zone', 'woreda', 'kebele'])],
            'geography_aggregation' => ['nullable', Rule::in(['sum', 'average', 'non_additive'])],
        ])->validate();
        $preset = IndicatorContractPreset::query()
            ->where('code', $validated['code'])
            ->where('is_active', true)
            ->firstOrFail();
        $validated = [
            ...$validated,
            ...$preset->only(['title', 'domain', 'definition', 'numerator', 'denominator', 'unit', 'period', 'source_path', 'calculation_method', 'quality_rules']),
        ];
        $validated = [...$validated, ...$this->validatedDiseaseScope($validated)];
        $validated = [...$validated, ...$this->validatedGeographyScope($validated)];
        $this->assertDependenciesBelongToEthiopia($dependencies);
        if ($validated['supersedes_id'] ?? null) {
            $superseded = IndicatorContract::query()->where('country_code', config('health_financing.instance.country_code'))->find($validated['supersedes_id']);
            if ($superseded === null || $superseded->code !== $validated['code']) {
                throw ValidationException::withMessages(['supersedes_id' => 'A superseded contract must be an Ethiopia-scoped version of the same indicator code.']);
            }
        }

        return DB::transaction(function () use ($steward, $validated, $dependencies): IndicatorContract {
            $contract = IndicatorContract::create([...$validated, 'contract_id' => (string) Str::uuid(), 'country_code' => config('health_financing.instance.country_code'), 'status' => IndicatorContractStatus::Draft, 'created_by_user_id' => $steward->id]);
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

    /** @param array<string, mixed> $attributes @return array{disease_applicability: string, disease_classification_version: ?string, disease_aggregation: ?string, disease_scope: ?array<int, string>} */
    private function validatedDiseaseScope(array $attributes): array
    {
        $applicability = $attributes['disease_applicability'] ?? 'none';
        if ($applicability === 'none') {
            return ['disease_applicability' => 'none', 'disease_classification_version' => null, 'disease_aggregation' => null, 'disease_scope' => null];
        }

        $version = $attributes['disease_classification_version'] ?? null;
        $scope = array_values(array_unique($attributes['disease_scope'] ?? []));
        if ($version === null || $scope === [] || ($attributes['disease_aggregation'] ?? null) === null) {
            throw ValidationException::withMessages(['disease_scope' => 'Disease indicators must declare a classification version, aggregation behavior, and at least one disease code.']);
        }
        $classification = DiseaseClassification::query()->where('dimension', 'disease')->where('version', $version)->first();
        if ($classification === null || ! $classification->isVerified()) {
            throw ValidationException::withMessages(['disease_classification_version' => 'The disease classification must be verified before use.']);
        }
        $validCodes = DiseaseCode::query()->where('disease_classification_id', $classification->id)->whereIn('code', $scope)->where('is_selectable', true)->pluck('code')->all();
        if (count($validCodes) !== count($scope)) {
            throw ValidationException::withMessages(['disease_scope' => 'Every disease scope code must be selectable in the verified classification.']);
        }

        return ['disease_applicability' => 'specific', 'disease_classification_version' => $version, 'disease_aggregation' => $attributes['disease_aggregation'], 'disease_scope' => $scope];
    }

    /** @param array<string, mixed> $attributes @return array{geography_applicability: string, geography_levels: ?array<int, string>, geography_aggregation: ?string} */
    private function validatedGeographyScope(array $attributes): array
    {
        $applicability = $attributes['geography_applicability'] ?? 'national_only';
        if ($applicability === 'national_only') {
            return ['geography_applicability' => $applicability, 'geography_levels' => null, 'geography_aggregation' => null];
        }
        $levels = array_values(array_unique($attributes['geography_levels'] ?? []));
        if ($levels === [] || ($attributes['geography_aggregation'] ?? null) === null) {
            throw ValidationException::withMessages(['geography_levels' => 'Regional indicators must declare at least one geography level and aggregation behavior.']);
        }
        if ($applicability === 'regional' && in_array('national', $levels, true)) {
            throw ValidationException::withMessages(['geography_levels' => 'Regional geography levels cannot include national.']);
        }

        return ['geography_applicability' => $applicability, 'geography_levels' => $levels, 'geography_aggregation' => $attributes['geography_aggregation']];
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
        $work = ApprovalWork::create([
            'work_type' => 'indicator',
            'owner_id' => $contract->created_by_user_id,
            'country_code' => $contract->country_code,
            'subject_type' => $contract->getMorphClass(),
            'subject_id' => $contract->id,
            'action' => 'approve:indicator',
            'submitted_by_user_id' => $steward->id,
        ]);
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
        $this->approvalService->complete($contract->approvalWork, $approver, ApprovalWorkStatus::Approved);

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

    /**
     * @return Collection<int, IndicatorContractPreset>
     */
    private function presets(): Collection
    {
        return IndicatorContractPreset::query()->where('is_active', true)->orderBy('code')->get();
    }
}
