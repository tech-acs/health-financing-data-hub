<?php

namespace App\Services;

use App\Enums\ApprovalWorkStatus;
use App\Enums\DerivedIndicatorQualityStatus;
use App\Enums\DisclosureClearanceDecision;
use App\Enums\GeographyLevel;
use App\Enums\ShaAccountStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\AccountingRound;
use App\Models\ApprovalWork;
use App\Models\DerivedIndicator;
use App\Models\DisclosureClearance;
use App\Models\Geography;
use App\Models\IchaClassification;
use App\Models\IndicatorContract;
use App\Models\ReleasePackageItem;
use App\Models\ReleaseSupersession;
use App\Models\ReleaseWithdrawal;
use App\Models\ShaAccount;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StatisticalReleasePackageService
{
    public function __construct(private readonly ApprovalService $approvalService, private readonly ShaAccountService $accountService) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array{type: string, id: int}>  $items
     */
    public function assemble(User $steward, array $attributes, array $items): StatisticalReleasePackage
    {
        Gate::forUser($steward)->authorize('create', StatisticalReleasePackage::class);
        $validated = validator($attributes, [
            'reference_period' => ['required', 'string', 'max:100'],
            'reference_periods' => ['prohibited'],
            'version' => ['required', 'string', 'max:50'],
            'scope' => ['required', 'array', 'min:1'],
            'is_partial' => ['nullable', 'boolean'],
            'excluded_outputs' => ['nullable', 'array'],
            'domain_gaps' => ['nullable', 'array'],
            'quality_assessment' => ['required', 'array', 'min:1'],
            'limitations' => ['nullable', 'array'],
            'methods' => ['nullable', 'array'],
            'adjustments' => ['nullable', 'array'],
            'accounting_round_id' => ['required', 'integer'],
        ])->validate();
        $round = AccountingRound::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($validated['accounting_round_id']);
        if ($round->getRawOriginal('status') !== 'OPEN') {
            throw ValidationException::withMessages(['accounting_round_id' => 'Only open accounting rounds can receive new release packages.']);
        }
        if (StatisticalReleasePackage::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('reference_period', $validated['reference_period'])
            ->where('version', $validated['version'])
            ->exists()) {
            throw ValidationException::withMessages(['version' => 'A release package with this version already exists for the selected reference period. Choose a new version.']);
        }
        $this->assertPartialScope($validated);
        $resolvedItems = $this->resolveItems($items, $validated['reference_period'], $validated['scope'], $round, $steward);

        return DB::transaction(function () use ($steward, $validated, $resolvedItems, $round): StatisticalReleasePackage {
            $manifest = $resolvedItems->map(fn (array $item): array => $item['manifest'])->values()->all();
            $package = StatisticalReleasePackage::create([
                ...$validated,
                'package_id' => (string) Str::uuid(),
                'country_code' => config('health_financing.instance.country_code'),
                'accounting_round_id' => $round->id,
                'reference_periods' => [$validated['reference_period']],
                'is_partial' => (bool) ($validated['is_partial'] ?? false),
                'included_outputs' => $resolvedItems->map(fn (array $item): array => $item['output'])->values()->all(),
                'excluded_outputs' => $validated['excluded_outputs'] ?? [],
                'domain_gaps' => $validated['domain_gaps'] ?? [],
                'limitations' => $validated['limitations'] ?? [],
                'methods' => $validated['methods'] ?? [],
                'adjustments' => $validated['adjustments'] ?? [],
                'provenance' => ['assembled_at' => now()->toIso8601String(), 'country_code' => config('health_financing.instance.country_code')],
                'dependency_manifest' => $manifest,
                'status' => StatisticalReleasePackageStatus::Draft,
                'is_current' => false,
                'created_by_user_id' => $steward->id,
            ]);
            foreach ($resolvedItems as $item) {
                ReleasePackageItem::create(['statistical_release_package_id' => $package->id, ...$item['record']]);
            }

            return $package->load('items');
        });
    }

    public function submitForReview(StatisticalReleasePackage $package, User $steward): StatisticalReleasePackage
    {
        Gate::forUser($steward)->authorize('update', $package);
        if ($package->getRawOriginal('status') !== StatisticalReleasePackageStatus::Draft->value) {
            throw ValidationException::withMessages(['package' => 'Only draft packages can be submitted for review.']);
        }
        if ($package->items()->count() === 0) {
            throw ValidationException::withMessages(['items' => 'A release package must include at least one approved output.']);
        }
        $work = ApprovalWork::create([
            'work_type' => 'package',
            'owner_id' => $package->created_by_user_id,
            'country_code' => $package->country_code,
            'subject_type' => $package->getMorphClass(),
            'subject_id' => $package->id,
            'action' => 'approve:package',
            'submitted_by_user_id' => $steward->id,
        ]);
        $package->update(['status' => StatisticalReleasePackageStatus::Review, 'approval_work_id' => $work->id, 'reviewer_user_id' => $steward->id]);

        return $package->refresh();
    }

    public function approve(StatisticalReleasePackage $package, User $approver): StatisticalReleasePackage
    {
        if ($package->getRawOriginal('status') !== StatisticalReleasePackageStatus::Review->value || $package->approval_work_id === null) {
            throw ValidationException::withMessages(['package' => 'Only packages under review can be approved.']);
        }
        $this->approvalService->check($approver, ['work_id' => $package->approval_work_id, 'action' => 'approve:package']);

        return DB::transaction(function () use ($package, $approver): StatisticalReleasePackage {
            $package = StatisticalReleasePackage::query()->with(['items.shaAccount.reconciliationChecks', 'items.shaAccount.rows', 'items.derivedIndicator.contract'])->lockForUpdate()->findOrFail($package->id);
            if (collect($package->getAttribute('affected_dependencies') ?? [])->contains(fn ($entry): bool => is_array($entry) && ($entry['reason'] ?? null) === 'source_authorization_withdrawn')) {
                throw ValidationException::withMessages(['items' => 'The release requires review after source authorization withdrawal.']);
            }
            foreach ($package->items as $item) {
                if (! $this->itemIsEligible($item, $package)) {
                    throw ValidationException::withMessages(['items' => 'Every included output must remain approved, Ethiopia-scoped, and aligned to the package period and scope.']);
                }
                if ($item->shaAccount instanceof ShaAccount) {
                    $this->accountService->verifyExchangeAccess($item->shaAccount, $approver);
                }
                if ($item->derivedIndicator instanceof DerivedIndicator) {
                    $this->verifyIndicatorAccess($item->derivedIndicator, $approver);
                }
            }
            $excludedOutputs = $package->getAttribute('excluded_outputs');
            $domainGaps = $package->getAttribute('domain_gaps');
            $limitations = $package->getAttribute('limitations');
            if ($package->getAttribute('is_partial') && (empty($excludedOutputs) || empty($domainGaps) || empty($limitations))) {
                throw ValidationException::withMessages(['scope' => 'Partial packages must list exclusions, domain gaps, and accepted limitations.']);
            }
            $this->applyDisclosureOutcomes($package);
            $package->update(['quality_assessment' => $this->qualityAssessment($package)]);
            DB::table($package->getTable())->where('country_code', $package->country_code)->where('reference_period', $package->reference_period)->where('is_current', true)->update(['is_current' => false, 'updated_at' => now()]);
            $package->update(['status' => StatisticalReleasePackageStatus::Approved, 'is_current' => true, 'approver_user_id' => $approver->id, 'decided_at' => now()]);
            $this->approvalService->complete($package->approvalWork, $approver, ApprovalWorkStatus::Approved);

            return $package->refresh();
        });
    }

    public function reject(StatisticalReleasePackage $package, User $approver, string $reason): StatisticalReleasePackage
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A rejection reason is required.']);
        }

        if ($package->getRawOriginal('status') !== StatisticalReleasePackageStatus::Review->value || $package->approval_work_id === null) {
            throw ValidationException::withMessages(['package' => 'Only packages under review can be rejected.']);
        }
        $this->approvalService->check($approver, ['work_id' => $package->approval_work_id, 'action' => 'approve:package']);
        $package->update(['status' => StatisticalReleasePackageStatus::Rejected, 'rejection_reason' => $reason, 'approver_user_id' => $approver->id, 'decided_at' => now()]);
        $this->approvalService->complete($package->approvalWork, $approver, ApprovalWorkStatus::Rejected, $reason);

        return $package->refresh();
    }

    /** @param array<string, mixed> $attributes */
    public function supersede(User $steward, User $approver, StatisticalReleasePackage $oldPackage, StatisticalReleasePackage $replacement, array $attributes): ReleaseSupersession
    {
        Gate::forUser($steward)->authorize('supersede', $oldPackage);
        $validated = validator($attributes, ['reason' => ['required', 'string', 'max:5000'], 'affected_scope' => ['required', 'array', 'min:1'], 'impact' => ['required', 'array', 'min:1'], 'affected_dependencies' => ['required', 'array']])->validate();
        if ($oldPackage->getRawOriginal('status') !== StatisticalReleasePackageStatus::Approved->value || $replacement->getRawOriginal('status') !== StatisticalReleasePackageStatus::Approved->value || $oldPackage->country_code !== config('health_financing.instance.country_code') || $replacement->country_code !== $oldPackage->country_code || $replacement->reference_period !== $oldPackage->reference_period || $replacement->version === $oldPackage->version) {
            throw ValidationException::withMessages(['package' => 'Only a distinct approved Ethiopia package version for the same period can supersede the current package.']);
        }
        $this->approvalService->check($approver, ['work_id' => $oldPackage->approval_work_id, 'action' => 'approve:package']);

        return DB::transaction(function () use ($steward, $approver, $oldPackage, $replacement, $validated): ReleaseSupersession {
            $oldPackage = StatisticalReleasePackage::query()->lockForUpdate()->findOrFail($oldPackage->id);
            $replacement = StatisticalReleasePackage::query()->lockForUpdate()->findOrFail($replacement->id);
            if ($oldPackage->getRawOriginal('status') !== StatisticalReleasePackageStatus::Approved->value || $replacement->getRawOriginal('status') !== StatisticalReleasePackageStatus::Approved->value) {
                throw ValidationException::withMessages(['package' => 'Release state changed while governance was being approved.']);
            }
            if (collect($replacement->getAttribute('affected_dependencies') ?? [])->contains(fn ($entry): bool => is_array($entry) && ($entry['reason'] ?? null) === 'source_authorization_withdrawn')) {
                throw ValidationException::withMessages(['package' => 'A release awaiting source authorization review cannot be made current.']);
            }
            $oldPackage->update(['status' => StatisticalReleasePackageStatus::Superseded, 'is_current' => false, 'superseded_by_id' => $replacement->id, 'affected_dependencies' => [...($oldPackage->getAttribute('affected_dependencies') ?? []), ...$validated['affected_dependencies']]]);
            DB::table($replacement->getTable())->where('id', $replacement->id)->update(['is_current' => true, 'updated_at' => now()]);

            return ReleaseSupersession::create(['supersession_id' => (string) Str::uuid(), 'superseded_package_id' => $oldPackage->id, 'replacement_package_id' => $replacement->id, 'country_code' => $oldPackage->country_code, 'reference_period' => $oldPackage->reference_period, 'reason' => $validated['reason'], 'affected_scope' => $validated['affected_scope'], 'old_manifest' => $oldPackage->dependency_manifest, 'new_manifest' => $replacement->dependency_manifest, 'impact' => $validated['impact'], 'affected_dependencies' => $validated['affected_dependencies'], 'reviewer_user_id' => $steward->id, 'approver_user_id' => $approver->id, 'effective_at' => now()]);
        });
    }

    public function withdraw(User $steward, User $approver, StatisticalReleasePackage $package, string $reason, array $scope, array $affectedDependencies = []): StatisticalReleasePackage
    {
        Gate::forUser($steward)->authorize('withdraw', $package);
        if ($package->getRawOriginal('status') !== StatisticalReleasePackageStatus::Approved->value || blank($reason)) {
            throw ValidationException::withMessages(['package' => 'Only approved packages with a withdrawal reason can be withdrawn.']);
        }
        $this->approvalService->check($approver, ['work_id' => $package->approval_work_id, 'action' => 'approve:package']);
        $package->update(['status' => StatisticalReleasePackageStatus::Withdrawn, 'is_current' => false, 'withdrawn_at' => now(), 'withdrawal_reason' => $reason, 'withdrawal_scope' => $scope, 'affected_dependencies' => [...($package->getAttribute('affected_dependencies') ?? []), ...$affectedDependencies]]);
        ReleaseWithdrawal::create(['withdrawal_id' => (string) Str::uuid(), 'package_id' => $package->id, 'country_code' => $package->country_code, 'reference_period' => $package->reference_period, 'reason' => $reason, 'scope' => $scope, 'manifest' => $package->dependency_manifest, 'affected_dependencies' => $affectedDependencies, 'reviewer_user_id' => $steward->id, 'approver_user_id' => $approver->id, 'effective_at' => now()]);

        return $package->refresh();
    }

    /** @param array<int, array{type: string, id: int}> $items @return Collection<int, array{record: array<string, mixed>, output: array<string, mixed>, manifest: array<string, mixed>}> */
    private function resolveItems(array $items, string $period, array $scope, AccountingRound $round, User $steward): Collection
    {
        if ($items === []) {
            throw ValidationException::withMessages(['items' => 'Select at least one approved account or derived indicator.']);
        }
        $resolved = collect();
        foreach ($items as $item) {
            if (! in_array($item['type'], ['sha_account', 'derived_indicator'], true)) {
                throw ValidationException::withMessages(['items' => 'Package output type is invalid.']);
            }
            if ($item['type'] === 'sha_account') {
                $account = ShaAccount::query()->with('rows')->where('country_code', config('health_financing.instance.country_code'))->find($item['id']);
                if ($account === null || $account->accounting_round_id !== $round->id || $account->getAttribute('period') !== $period || $account->getAttribute('geography') !== ($scope['geography'] ?? $account->getAttribute('geography'))) {
                    throw ValidationException::withMessages(['items' => 'Every SHA account must belong to the selected round and match the Ethiopia package period and geography.']);
                }
                $this->accountService->verifyExchangeAccess($account, $steward);
                $resolved->push($this->resolvedAccount($account));
            } else {
                $indicator = DerivedIndicator::query()->where('country_code', config('health_financing.instance.country_code'))->find($item['id']);
                $contract = $indicator?->contract;
                if ($indicator === null || ! $contract instanceof IndicatorContract || $indicator->accounting_round_id !== $round->id || $indicator->getAttribute('period') !== $period || $indicator->getAttribute('geography') !== ($scope['geography'] ?? $indicator->getAttribute('geography')) || ! $this->geographyScopeMatches($indicator, $contract) || ! $this->diseaseScopeMatches($indicator)) {
                    throw ValidationException::withMessages(['items' => 'Every derived indicator must belong to the selected round and match the Ethiopia package period and geography.']);
                }
                $this->verifyIndicatorAccess($indicator, $steward);
                $resolved->push($this->resolvedIndicator($indicator));
            }
        }

        return $resolved;
    }

    private function verifyIndicatorAccess(DerivedIndicator $indicator, User $actor): void
    {
        foreach ($indicator->getAttribute('dependency_manifest') ?? [] as $dependency) {
            if (is_array($dependency) && isset($dependency['sha_account_id'])) {
                $account = ShaAccount::query()->where('country_code', $actor->country_code)->findOrFail($dependency['sha_account_id']);
                $this->accountService->verifyExchangeAccess($account, $actor);
            }
        }
    }

    private function resolvedAccount(ShaAccount $account): array
    {
        return ['record' => ['output_type' => 'sha_account', 'sha_account_id' => $account->id, 'derived_indicator_id' => null, 'output_code' => $account->account_id, 'output_version' => $account->version, 'period' => $account->period, 'geography' => $account->geography, 'lineage' => ['account_id' => $account->account_id, 'version' => $account->version, 'source_lineage' => $account->source_lineage, 'mapping_lineage' => $account->mapping_lineage]], 'output' => ['type' => 'sha_account', 'code' => $account->account_id, 'version' => $account->version], 'manifest' => ['type' => 'sha_account', 'id' => $account->id, 'version' => $account->version, 'period' => $account->period, 'geography' => $account->geography, 'lineage' => ['source_lineage' => $account->source_lineage, 'mapping_lineage' => $account->mapping_lineage]]];
    }

    private function resolvedIndicator(DerivedIndicator $indicator): array
    {
        $geographyRecord = Geography::query()->where('code', $indicator->geography)->where('is_active', true)->firstOrFail();
        $geography = $indicator->geography;
        $rawLineage = $indicator->getAttribute('lineage');
        $lineage = is_array($rawLineage) ? $rawLineage : [];
        $rawGeographyLevel = $geographyRecord->getAttribute('level');
        $geographyLevel = $rawGeographyLevel instanceof GeographyLevel ? $rawGeographyLevel : GeographyLevel::from((string) $rawGeographyLevel);
        $geographyMetadata = ['geography_id' => $geographyRecord->id, 'geography' => $geography, 'geography_level' => $geographyLevel->value, 'geography_name' => $geographyRecord->name];

        return ['record' => ['output_type' => 'derived_indicator', 'sha_account_id' => null, 'derived_indicator_id' => $indicator->id, 'output_code' => $indicator->code, 'output_version' => $indicator->result_version, 'period' => $indicator->period, ...$geographyMetadata, 'disease_code' => $indicator->disease_code, 'disease_classification_version' => $indicator->disease_classification_version, 'lineage' => ['derived_indicator_id' => $indicator->derived_indicator_id, 'contract_version' => $indicator->contract_version, 'is_restricted' => $indicator->is_restricted, 'dependency_manifest' => $indicator->dependency_manifest, ...$geographyMetadata, 'disease_code' => $indicator->disease_code, 'disease_classification_version' => $indicator->disease_classification_version]], 'output' => ['type' => 'derived_indicator', 'code' => $indicator->code, 'version' => $indicator->result_version, ...$geographyMetadata, 'disease_code' => $indicator->disease_code], 'manifest' => ['type' => 'derived_indicator', 'id' => $indicator->id, 'version' => $indicator->result_version, 'period' => $indicator->period, ...$geographyMetadata, 'disease_code' => $indicator->disease_code, 'disease_classification_version' => $indicator->disease_classification_version, 'is_restricted' => $indicator->is_restricted, 'lineage' => [...$lineage, ...$geographyMetadata]]];
    }

    private function diseaseScopeMatches(DerivedIndicator $indicator): bool
    {
        $contract = $indicator->contract;
        if (! $contract instanceof IndicatorContract || $contract->disease_applicability === 'none') {
            return $indicator->disease_code === null && $indicator->disease_classification_version === null;
        }

        return $indicator->disease_code !== null
            && $indicator->disease_classification_version === $contract->disease_classification_version
            && in_array($indicator->disease_code, $contract->disease_scope ?? [], true)
            && IchaClassification::query()->where('dimension', 'DIS')->where('version', $contract->disease_classification_version)->where('verification_status', 'VERIFIED')->whereHas('codes', fn ($query) => $query->where('code', $indicator->disease_code)->where('is_selectable', true))->exists();
    }

    private function geographyScopeMatches(DerivedIndicator $indicator, ?IndicatorContract $contract): bool
    {
        $geography = Geography::query()->where('code', $indicator->geography)->where('is_active', true)->first();
        if ($geography === null || $indicator->geography_id === null || $indicator->geography_id !== $geography->id || $contract === null) {
            return false;
        }
        $rawLevel = $geography->getAttribute('level');
        $level = ($rawLevel instanceof GeographyLevel ? $rawLevel : GeographyLevel::from((string) $rawLevel))->value;
        $applicability = $contract->geography_applicability ?? 'national_only';

        return ($level === 'national' && $applicability !== 'regional')
            || ($level !== 'national' && in_array($applicability, ['regional', 'national_and_regional'], true) && in_array($level, $contract->geography_levels ?? [], true) && $contract->geography_aggregation !== null);
    }

    private function itemIsEligible(ReleasePackageItem $item, StatisticalReleasePackage $package): bool
    {
        if ($item->output_type === 'sha_account') {
            $account = $item->shaAccount;
            $scope = $package->getAttribute('scope');
            $scope = is_array($scope) ? $scope : [];

            return $account instanceof ShaAccount && $account->getAttribute('accounting_round_id') === $package->getAttribute('accounting_round_id') && $account->getAttribute('version') === $item->getAttribute('output_version') && $account->getAttribute('country_code') === $package->getAttribute('country_code') && $account->getRawOriginal('status') === ShaAccountStatus::Approved->value && $account->getAttribute('period') === $package->getAttribute('reference_period') && $account->getAttribute('geography') === ($scope['geography'] ?? $account->getAttribute('geography')) && $account->rows()->exists() && ! $account->qualityFindings()->where('severity', 'CRITICAL')->where('resolved', false)->exists();
        }
        $indicator = $item->derivedIndicator;
        if (! $indicator instanceof DerivedIndicator) {
            return false;
        }
        $scope = $package->getAttribute('scope');
        $scope = is_array($scope) ? $scope : [];
        $contract = $indicator->contract;
        if (! $contract instanceof IndicatorContract || $contract->getRawOriginal('status') !== 'APPROVED') {
            return false;
        }
        $scopeAudience = $scope['audience'] ?? 'private';
        if ($indicator->is_restricted && ! DisclosureClearance::query()->where(function ($query) use ($package): void {
            $query->where('statistical_release_package_id', $package->id)->orWhereNull('statistical_release_package_id');
        })->where('output_type', 'derived_indicator')->where('output_id', $indicator->id)->where('audience', $scopeAudience)->whereIn('decision', [DisclosureClearanceDecision::Cleared->value, DisclosureClearanceDecision::Generalized->value])->where(function ($query): void {
            $query->whereNull('re_review_at')->orWhere('re_review_at', '>=', now());
        })->exists()) {
            return false;
        }

        return $indicator->getAttribute('accounting_round_id') === $package->getAttribute('accounting_round_id') && $indicator->getAttribute('result_version') === $item->getAttribute('output_version') && $indicator->getAttribute('country_code') === $package->getAttribute('country_code') && $indicator->getAttribute('period') === $package->getAttribute('reference_period') && $indicator->getAttribute('geography') === ($scope['geography'] ?? $indicator->getAttribute('geography')) && $this->geographyScopeMatches($indicator, $contract) && $this->diseaseScopeMatches($indicator) && ((bool) $package->getAttribute('is_partial') || $indicator->getAttribute('quality_status') !== DerivedIndicatorQualityStatus::Partial);
    }

    /**
     * @return array{status: string, assessed_at: string, outputs: array<int, array<string, mixed>>}
     */
    public function qualityAssessment(StatisticalReleasePackage $package): array
    {
        $status = 'PASS';
        $outputs = [];

        foreach ($package->items as $item) {
            $outputStatus = 'PASS';

            if ($item->output_type === 'sha_account' && $item->shaAccount instanceof ShaAccount) {
                $latestCheck = $item->shaAccount->reconciliationChecks->sortByDesc('id')->first();
                $outputStatus = $latestCheck?->getRawOriginal('status') === 'FAIL' ? 'FAIL' : ($item->shaAccount->is_partial ? 'PARTIAL' : 'PASS');
                $outputs[] = ['type' => 'sha_account', 'version' => $item->shaAccount->version, 'status' => $outputStatus];
            } elseif ($item->derivedIndicator instanceof DerivedIndicator) {
                $outputStatus = (string) $item->derivedIndicator->getRawOriginal('quality_status');
                $outputs[] = ['type' => 'derived_indicator', 'version' => $item->derivedIndicator->result_version, 'status' => $outputStatus];
            }

            if ($outputStatus === 'FAIL') {
                $status = 'FAIL';
            } elseif ($outputStatus === 'PARTIAL' && $status === 'PASS') {
                $status = 'PARTIAL';
            }
        }

        return ['status' => $status, 'assessed_at' => now()->toIso8601String(), 'outputs' => $outputs];
    }

    private function assertPartialScope(array $validated): void
    {
        if (($validated['is_partial'] ?? false) && (empty($validated['excluded_outputs']) || empty($validated['domain_gaps']) || empty($validated['limitations']))) {
            throw ValidationException::withMessages(['scope' => 'Partial packages require excluded outputs, domain gaps, and limitations.']);
        }
    }

    private function applyDisclosureOutcomes(StatisticalReleasePackage $package): void
    {
        $included = $package->getAttribute('included_outputs');
        $included = is_array($included) ? $included : [];
        $limitations = $package->getAttribute('limitations');
        $limitations = is_array($limitations) ? $limitations : [];
        foreach ($package->items as $item) {
            $indicator = $item->derivedIndicator;
            if ($item->output_type !== 'derived_indicator' || ! $indicator instanceof DerivedIndicator || ! $indicator->getAttribute('is_restricted')) {
                continue;
            }
            $scope = $package->getAttribute('scope');
            $scope = is_array($scope) ? $scope : [];
            $clearance = DisclosureClearance::query()->where('output_type', 'derived_indicator')->where('output_id', $item->derived_indicator_id)->where('audience', $scope['audience'] ?? 'private')->whereIn('decision', [DisclosureClearanceDecision::Cleared->value, DisclosureClearanceDecision::Generalized->value])->latest('reviewed_at')->first();
            if ($clearance !== null && $clearance->getRawOriginal('decision') === DisclosureClearanceDecision::Generalized->value) {
                $limitations[] = ['output_id' => $item->derived_indicator_id, 'disclosure' => 'GENERALIZED', 'transformation' => $clearance->transformation, 'limitation' => $clearance->limitations];
            }
        }
        $package->update(['included_outputs' => $included, 'limitations' => $limitations]);
    }
}
