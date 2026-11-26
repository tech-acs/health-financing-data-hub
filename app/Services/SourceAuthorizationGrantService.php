<?php

namespace App\Services;

use App\Enums\ApprovalWorkStatus;
use App\Enums\SourceAuthorizationGrantEventType;
use App\Enums\SourceAuthorizationGrantStatus;
use App\Enums\SourceAuthorizationOperation;
use App\Enums\SourceIngestionPipelineStatus;
use App\Exceptions\SourceAuthorizationGrantTransitionException;
use App\Models\ApprovalWork;
use App\Models\BuiltInPipelineRun;
use App\Models\DataSource;
use App\Models\DerivedIndicator;
use App\Models\ExchangeDataset;
use App\Models\Geography;
use App\Models\GhedSubmissionPackage;
use App\Models\NationalReportArtifact;
use App\Models\ShaAccount;
use App\Models\SimulatorRun;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceAuthorizationGrantEvent;
use App\Models\SourceAuthorizationWithdrawal;
use App\Models\SourceIngestionPipeline;
use App\Models\SourceOwner;
use App\Models\SourceRow;
use App\Models\SourceSubmission;
use App\Models\StagedSource;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use App\Models\WarehouseDatasetVersion;
use App\Services\Processing\DatasetDependencyService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SourceAuthorizationGrantService
{
    public function __construct(private readonly ApprovalService $approvalService, private readonly ReleaseAuthorizationImpactService $releaseImpact, private readonly DatasetDependencyService $dependencies, private readonly SourceRetentionPurgeService $retentionPurge) {}

    /** @param array<string, string> $scope @return array<string, array<int, int>> */
    public function impact(User $administrator, SourceAuthorizationGrant $grant, array $scope = []): array
    {
        Gate::forUser($administrator)->authorize('view', $grant);
        if ($grant->source_wide && in_array('*', $scope, true)) {
            $scope = [];
        }
        $impact = ['warehouse' => [], 'processing_run' => [], 'built_in_run' => [], 'exchange' => [], 'sha_account' => [], 'derived_indicator' => [], 'release' => [], 'ghed_submission' => [], 'national_report' => [], 'simulator_run' => []];
        foreach (WarehouseDatasetVersion::query()->where('country_code', $grant->country_code)
            ->where('source_authorization_grant_id', $grant->id)->lazyById(200) as $version) {
            if ($scope !== [] && array_intersect_assoc($scope, $version->authorized_scope ?? []) !== $scope) {
                continue;
            }
            $impact['warehouse'][] = $version->id;
            foreach ($this->dependencies->dependents($grant->country_code, 'warehouse', $version->id) as $node) {
                if (array_key_exists($node['kind'], $impact)) {
                    $impact[$node['kind']][] = $node['id'];
                }
            }
        }
        $affectedRevisions = $this->retentionPurge->affectedRevisionIds($grant->country_code, $impact['warehouse']);
        $impact['built_in_run'] = [
            ...$impact['built_in_run'],
            ...BuiltInPipelineRun::query()->where('country_code', $grant->country_code)
                ->where(fn ($query) => $query->whereIn('warehouse_dataset_version_id', $impact['warehouse'])
                    ->orWhereIn('tabular_preparation_revision_id', $affectedRevisions))->pluck('id')->all(),
        ];
        foreach (ExchangeDataset::query()->select(['id', 'country_code', 'processing_run_id', 'metadata'])->where('country_code', $grant->country_code)->lazyById(200) as $dataset) {
            if (collect($dataset->metadata['access_conditions'] ?? [])->contains(fn ($condition): bool => is_array($condition)
                && ($condition['grant_id'] ?? null) === $grant->id
                && ($scope === [] || array_intersect_assoc($scope, $condition['scope'] ?? []) === $scope))) {
                $impact['exchange'][] = $dataset->id;
                if ($dataset->processing_run_id !== null) {
                    $impact['processing_run'][] = $dataset->processing_run_id;
                }
            }
        }
        if ($impact['exchange'] !== []) {
            foreach (ShaAccount::query()->select(['id', 'country_code', 'source_lineage'])->where('country_code', $grant->country_code)->lazyById(200) as $account) {
                if (collect($account->getAttribute('source_lineage') ?? [])->contains(fn ($lineage): bool => is_array($lineage)
                    && in_array($lineage['exchange_version_id'] ?? null, $impact['exchange'], true))) {
                    $impact['sha_account'][] = $account->id;
                }
            }
        }
        $sourceIds = StagedSource::query()->where('country_code', $grant->country_code)
            ->where('source_authorization_grant_id', $grant->id)->pluck('staged_source_id');
        if ($sourceIds->isNotEmpty()) {
            foreach (ShaAccount::query()->select(['id', 'country_code', 'source_lineage'])->where('country_code', $grant->country_code)->lazyById(200) as $account) {
                if (collect($account->getAttribute('source_lineage') ?? [])->contains(function ($lineage) use ($sourceIds, $scope, $grant): bool {
                    if (! is_array($lineage) || ! $sourceIds->contains($lineage['staged_source_id'] ?? null)) {
                        return false;
                    }
                    if ($scope === []) {
                        return true;
                    }
                    $row = SourceRow::query()->withoutGlobalScope('retention')->where('country_code', $grant->country_code)->where('source_row_id', $lineage['source_row_id'] ?? null)->first();

                    return $row !== null && array_intersect_assoc($scope, $row->only(['concept', 'period', 'geography'])) === $scope;
                })) {
                    $impact['sha_account'][] = $account->id;
                }
            }
        }
        foreach (DerivedIndicator::query()->where('country_code', $grant->country_code)->lazyById(200) as $indicator) {
            if (collect($indicator->getAttribute('dependency_manifest') ?? [])->contains(fn ($dependency): bool => is_array($dependency)
                && in_array($dependency['sha_account_id'] ?? null, $impact['sha_account'], true))) {
                $impact['derived_indicator'][] = $indicator->id;
            }
        }
        foreach (StatisticalReleasePackage::query()->where('country_code', $grant->country_code)->with('items.derivedIndicator')->lazyById(100) as $package) {
            if ($package->items->contains(fn ($item): bool => in_array($item->sha_account_id, $impact['sha_account'], true)
                || in_array($item->derived_indicator_id, $impact['derived_indicator'], true))) {
                $impact['release'][] = $package->id;
            }
        }
        $impact['ghed_submission'] = GhedSubmissionPackage::query()->where('country_code', $grant->country_code)
            ->whereIn('statistical_release_package_id', $impact['release'])->pluck('id')->all();
        $impact['national_report'] = NationalReportArtifact::query()->where('country_code', $grant->country_code)
            ->whereIn('statistical_release_package_id', $impact['release'])->pluck('id')->all();
        $impact['simulator_run'] = SimulatorRun::query()->where('country_code', $grant->country_code)
            ->whereIn('statistical_release_package_id', $impact['release'])->pluck('id')->all();

        return array_map(fn (array $ids): array => array_values(array_unique($ids)), $impact);
    }

    /** @param array{concept: string, period: string, geography: string, operations: array<int, string>} $scope */
    public function withdraw(User $administrator, SourceAuthorizationGrant $grant, array $scope, string $reason): SourceAuthorizationWithdrawal
    {
        Gate::forUser($administrator)->authorize('update', $grant);
        $validated = Validator::make([...$scope, 'reason' => $reason], [
            'concept' => ['required', 'string', Rule::in($grant->source_wide ? ['*'] : ($grant->concepts ?? []))],
            'period' => ['required', 'string', Rule::in($grant->source_wide ? ['*'] : ($grant->periods ?? []))],
            'geography' => ['required', 'string', Rule::in($grant->source_wide ? ['*'] : ($grant->geographies ?? []))],
            'operations' => ['required', 'array', 'min:1'],
            'operations.*' => ['required', 'distinct', Rule::in($grant->operations ?? [])],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ])->validate();

        return DB::transaction(function () use ($administrator, $grant, $validated): SourceAuthorizationWithdrawal {
            $grant = SourceAuthorizationGrant::query()->where('country_code', config('health_financing.instance.country_code'))
                ->lockForUpdate()->findOrFail($grant->id);
            if ($grant->getRawOriginal('status') !== SourceAuthorizationGrantStatus::Active->value) {
                throw ValidationException::withMessages(['grant' => 'Only active grants can have a use withdrawn.']);
            }
            $withdrawal = SourceAuthorizationWithdrawal::create([
                ...$validated,
                'source_authorization_grant_id' => $grant->id,
                'actor_user_id' => $administrator->id,
                'country_code' => $grant->country_code,
                'retention_status' => in_array('retention', $validated['operations'], true) ? 'PENDING_REVIEW' : null,
            ]);
            if (array_intersect($validated['operations'], ['access', 'reuse', 'publication', 'retention'])) {
                $this->releaseImpact->flagForReview($grant);
            }

            return $withdrawal;
        });
    }

    public function reviewRetention(User $administrator, SourceAuthorizationWithdrawal $withdrawal, string $decision, string $note): SourceAuthorizationWithdrawal
    {
        $grant = SourceAuthorizationGrant::query()->findOrFail($withdrawal->source_authorization_grant_id);
        Gate::forUser($administrator)->authorize('update', $grant);
        Validator::make(['decision' => $decision, 'note' => $note], [
            'decision' => ['required', Rule::in(['purge', 'isolation_required'])],
            'note' => ['required', 'string', 'min:10', 'max:2000'],
        ])->validate();

        return DB::transaction(function () use ($administrator, $withdrawal, $grant, $decision, $note): SourceAuthorizationWithdrawal {
            $withdrawal = SourceAuthorizationWithdrawal::query()->where('country_code', $grant->country_code)
                ->lockForUpdate()->findOrFail($withdrawal->id);
            $operations = $withdrawal->getAttribute('operations');
            if (! is_array($operations) || ! in_array('retention', $operations, true) || $withdrawal->retention_status === 'PURGED') {
                throw ValidationException::withMessages(['decision' => 'This withdrawal does not have material awaiting retention review.']);
            }
            if ($decision === 'purge') {
                $this->purgeIsolatedMaterial($administrator, $grant, $withdrawal);
            }
            $withdrawal->update([
                'retention_status' => $decision === 'purge' ? 'PURGED' : 'ISOLATION_REQUIRED',
                'retention_reviewed_by_user_id' => $administrator->id,
                'retention_reviewed_at' => now(),
                'retention_review_note' => $note,
            ]);

            return $withdrawal;
        });
    }

    /** Redact immutable source material only after a recorded retention withdrawal; preserve identity and checksums for audit. */
    private function purgeIsolatedMaterial(User $administrator, SourceAuthorizationGrant $grant, SourceAuthorizationWithdrawal $withdrawal): void
    {
        if ($grant->source_wide) {
            throw ValidationException::withMessages(['decision' => 'Source-wide retention withdrawals require isolation before material can be purged.']);
        }
        $scope = $withdrawal->only(['concept', 'period', 'geography']);
        $impact = $this->impact($administrator, $grant, $scope);
        $submissions = SourceSubmission::query()->where('country_code', $grant->country_code)
            ->where('source_authorization_grant_id', $grant->id)->where('period', $scope['period'])
            ->where('geography', $scope['geography'])->get()->filter(fn (SourceSubmission $submission): bool => is_array($submission->getAttribute('concepts'))
                && in_array($scope['concept'], $submission->getAttribute('concepts'), true));
        if ($submissions->contains(fn (SourceSubmission $submission): bool => $submission->getAttribute('concepts') !== [$scope['concept']])) {
            throw ValidationException::withMessages(['decision' => 'A preserved source payload includes other concepts. Isolate the material before purging this scope.']);
        }
        $staged = StagedSource::query()->where('country_code', $grant->country_code)
            ->whereIn('source_submission_id', $submissions->pluck('id'))->get();
        $rows = SourceRow::query()->withoutGlobalScope('retention')->where('country_code', $grant->country_code)
            ->whereIn('staged_source_id', $staged->pluck('id'))->get();
        if ($rows->contains(fn (SourceRow $row): bool => $row->concept !== $scope['concept'] || $row->period !== $scope['period'] || $row->geography !== $scope['geography'] || $row->canonicalFacts()->exists())) {
            throw ValidationException::withMessages(['decision' => 'A source row is shared with another scope or derived material. Isolate it before purging.']);
        }
        $versions = WarehouseDatasetVersion::query()->where('country_code', $grant->country_code)
            ->whereIn('id', $impact['warehouse'])->get();
        $this->retentionPurge->assertIsolated($grant, $scope, $impact);
        foreach ([...$submissions, ...$staged, ...$versions] as $material) {
            $path = $material->file_path;
            if ($path === null || $path === '') {
                continue;
            }
            $disk = $material instanceof WarehouseDatasetVersion ? $material->storageDisk() : ($material instanceof StagedSource ? ($material->storage_disk ?? config('filesystems.default')) : config('filesystems.default'));
            if (SourceSubmission::query()->withoutInstanceScope()->where('file_path', $path)
                ->whereNotIn('id', $submissions->modelKeys())->exists()
                || StagedSource::query()->withoutInstanceScope()->where('file_path', $path)
                    ->where(fn ($query) => $query->where('storage_disk', $disk)->when($disk === config('filesystems.default'), fn ($query) => $query->orWhereNull('storage_disk')))
                    ->whereNotIn('id', $staged->modelKeys())->exists()
                || WarehouseDatasetVersion::query()->withoutInstanceScope()
                    ->where('file_path', $path)->whereNotIn('id', $versions->modelKeys())->get()
                    ->contains(fn (WarehouseDatasetVersion $other): bool => $other->storageDisk() === $disk)) {
                throw ValidationException::withMessages(['decision' => 'A preserved file is also used outside this scope. Isolate it before purging.']);
            }
        }
        foreach ([...$submissions, ...$staged, ...$versions] as $material) {
            $path = $material->file_path;
            $disk = Storage::disk($material instanceof WarehouseDatasetVersion ? $material->storageDisk() : ($material instanceof StagedSource ? ($material->storage_disk ?? config('filesystems.default')) : config('filesystems.default')));
            if ($path !== null && $path !== '' && $disk->exists($path) && ! $disk->delete($path)) {
                throw ValidationException::withMessages(['decision' => 'The preserved material could not be removed. Retry retention review.']);
            }
        }
        foreach ($submissions as $submission) {
            DB::table('source_submissions')->where('id', $submission->id)->where('country_code', $grant->country_code)
                ->update(['payload_content' => null, 'file_path' => null]);
        }
        foreach ($staged as $source) {
            DB::table('staged_sources')->where('id', $source->id)->where('country_code', $grant->country_code)
                ->update(['payload_content' => null, 'file_path' => null, 'payload_manifest' => json_encode([], JSON_THROW_ON_ERROR)]);
        }
        foreach ($rows as $row) {
            DB::table('source_rows')->where('id', $row->id)->where('country_code', $grant->country_code)->update([
                'source_code' => null, 'source_label' => '[purged]', 'value' => null, 'unit' => '[purged]',
                'payload_locator' => '[purged]', 'raw_payload' => null, 'lineage' => null,
            ]);
        }
        foreach ($versions as $version) {
            WarehouseDatasetVersion::query()->whereKey($version->id)->update(['preview' => '[]', 'file_path' => '', 'pipeline_manifest' => '[]']);
        }
        $this->retentionPurge->purge($grant, $impact);
    }

    /** @param array<string, mixed> $scope */
    public function permitsUse(int $grantId, array $scope, string $operation): bool
    {
        if (! isset($scope['concept'], $scope['period'], $scope['geography'])) {
            return false;
        }
        $grant = SourceAuthorizationGrant::query()->whereKey($grantId)
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', SourceAuthorizationGrantStatus::Active->value)
            ->where('effective_from', '<=', now())
            ->where(fn ($dates) => $dates->whereNull('effective_until')->orWhere('effective_until', '>=', now()))->first();

        return $grant !== null
            && ($grant->source_wide || in_array($scope['concept'], $grant->concepts ?? [], true))
            && ($grant->source_wide || in_array($scope['period'], $grant->periods ?? [], true))
            && ($grant->source_wide || in_array($scope['geography'], $grant->geographies ?? [], true))
            && in_array($operation, $grant->operations ?? [], true)
            && ! $this->isUseWithdrawn($grantId, $scope, $operation);
    }

    /** @param array<string, mixed> $scope */
    public function isUseWithdrawn(int $grantId, array $scope, string $operation): bool
    {
        if (! isset($scope['concept'], $scope['period'], $scope['geography'])) {
            return true;
        }

        return SourceAuthorizationWithdrawal::query()->where('country_code', config('health_financing.instance.country_code'))
            ->where('source_authorization_grant_id', $grantId)
            ->when($scope['concept'] !== '*', fn ($query) => $query->whereIn('concept', [$scope['concept'], '*']))
            ->when($scope['period'] !== '*', fn ($query) => $query->whereIn('period', [$scope['period'], '*']))
            ->when($scope['geography'] !== '*', fn ($query) => $query->whereIn('geography', [$scope['geography'], '*']))
            ->where(fn ($query) => $query->whereJsonContains('operations', $operation)->orWhereJsonContains('operations', 'retention'))->exists();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $administrator, array $attributes): SourceAuthorizationGrant
    {
        Gate::forUser($administrator)->authorize('create', SourceAuthorizationGrant::class);
        $sourceWide = ($attributes['source_wide'] ?? false) === true;
        if ($sourceWide) {
            $attributes['concepts'] = [];
            $attributes['periods'] = [];
            $attributes['geographies'] = [];
        }
        if (isset($attributes['source_name']) && ! isset($attributes['name'])) {
            $attributes['name'] = $attributes['source_name'];
        }
        $validated = Validator::make($attributes, [
            'data_source_id' => ['required', 'integer', 'exists:data_sources,id'],
            'name' => ['required', 'string', 'max:255'],
            'concepts' => [$sourceWide ? 'present' : 'required', 'array', ...($sourceWide ? [] : ['min:1'])],
            'concepts.*' => ['required', 'string', Rule::exists('domain_concepts', 'code')->where('country_code', config('health_financing.instance.country_code'))->where('is_active', true)],
            'periods' => [$sourceWide ? 'present' : 'required', 'array', ...($sourceWide ? [] : ['min:1'])],
            'periods.*' => ['required', 'string', Rule::exists('reporting_periods', 'label')->where('country_code', config('health_financing.instance.country_code'))],
            'geographies' => [$sourceWide ? 'present' : 'required', 'array', ...($sourceWide ? [] : ['min:1'])],
            'geographies.*' => ['required', Rule::exists('geographies', 'code')->where('country_code', config('health_financing.instance.country_code'))->where('is_active', true)],
            'operations' => ['required', 'array', 'min:1'],
            'operations.*' => ['required', Rule::enum(SourceAuthorizationOperation::class)],
            'authorized_user_ids' => ['required', 'array', 'min:1'],
            'authorized_user_ids.*' => ['required', 'integer'],
            'data_usage_terms' => ['required', 'string', 'max:6000'],
            'evidence_reference' => ['nullable', 'string', 'max:2048'],
            'effective_from' => ['required', 'date'],
            'effective_until' => ['nullable', 'date', 'after:effective_from'],
        ])->validate();
        $validated['concepts'] = array_values(array_unique($validated['concepts']));
        $validated['periods'] = array_values(array_unique($validated['periods']));
        $dataSource = DataSource::query()->with('provider')->findOrFail($validated['data_source_id']);
        if ($dataSource->country_code !== config('health_financing.instance.country_code') || $dataSource->status !== 'ACTIVE') {
            throw ValidationException::withMessages(['data_source_id' => 'The data source must be an active Ethiopia data source.']);
        }
        if (SourceOwner::query()->whereKey($dataSource->getAttribute('source_owner_id'))->value('country_code') !== config('health_financing.instance.country_code')) {
            throw ValidationException::withMessages(['data_source_id' => 'The data source provider must belong to Ethiopia.']);
        }
        $authorizedUserIds = $validated['authorized_user_ids'];
        if (User::query()->whereIn('id', $authorizedUserIds)->where('country_code', config('health_financing.instance.country_code'))->count() !== count($authorizedUserIds)) {
            throw ValidationException::withMessages(['authorized_user_ids' => 'Every authorized user must belong to Ethiopia.']);
        }

        $grant = DB::transaction(function () use ($administrator, $dataSource, $validated, $authorizedUserIds, $sourceWide): SourceAuthorizationGrant {
            $grant = SourceAuthorizationGrant::create([
                ...$validated,
                'source_wide' => $sourceWide,
                'source_owner_id' => $dataSource->getAttribute('source_owner_id'),
                'country_code' => config('health_financing.instance.country_code'),
                'status' => SourceAuthorizationGrantStatus::Draft,
                'created_by_user_id' => $administrator->id,
            ]);
            $grant->authorizedUsers()->sync($authorizedUserIds);
            $this->recordEvent($grant, $administrator, SourceAuthorizationGrantEventType::Created, null, SourceAuthorizationGrantStatus::Draft, null);

            return $grant;
        });

        return $grant;
    }

    public function submitForReview(SourceAuthorizationGrant $grant, User $administrator): SourceAuthorizationGrant
    {
        Gate::forUser($administrator)->authorize('update', $grant);
        DB::transaction(function () use ($grant, $administrator): void {
            $grant = SourceAuthorizationGrant::query()->lockForUpdate()->findOrFail($grant->id);
            $this->assertStatus($grant, SourceAuthorizationGrantStatus::Draft);
            if (! SourceIngestionPipeline::query()
                ->where('data_source_id', $grant->data_source_id)
                ->where('status', SourceIngestionPipelineStatus::Active->value)
                ->exists()) {
                throw ValidationException::withMessages(['pipeline' => 'The selected source system must have an active ingestion pipeline before the grant can be submitted for review.']);
            }
            if (blank($grant->evidence_reference)) {
                throw ValidationException::withMessages(['evidence_reference' => 'Supporting evidence is required before a grant can be submitted for review.']);
            }
            $approvalWork = ApprovalWork::create([
                'work_type' => 'grant',
                'owner_id' => $grant->created_by_user_id,
                'country_code' => $grant->country_code,
                'subject_type' => $grant->getMorphClass(),
                'subject_id' => $grant->id,
                'action' => 'approve:grant',
                'submitted_by_user_id' => $administrator->id,
            ]);
            $grant->update([
                'status' => SourceAuthorizationGrantStatus::Review,
                'reviewed_by_user_id' => $administrator->id,
                'approval_work_id' => $approvalWork->id,
            ]);
            $this->recordEvent($grant, $administrator, SourceAuthorizationGrantEventType::SubmittedForReview, SourceAuthorizationGrantStatus::Draft, SourceAuthorizationGrantStatus::Review, null);
        });

        return $grant->refresh();
    }

    public function activate(SourceAuthorizationGrant $grant, User $administrator): SourceAuthorizationGrant
    {
        Gate::forUser($administrator)->authorize('update', $grant);
        DB::transaction(function () use ($grant, $administrator): void {
            $grant = SourceAuthorizationGrant::query()->lockForUpdate()->findOrFail($grant->id);
            $this->assertStatus($grant, SourceAuthorizationGrantStatus::Review);
            if ($grant->approval_work_id === null) {
                throw ValidationException::withMessages(['approval' => 'Grant approval work is missing.']);
            }
            $this->approvalService->check($administrator, [
                'work_id' => $grant->approval_work_id,
                'action' => 'approve:grant',
            ]);
            $grant->update(['status' => SourceAuthorizationGrantStatus::Active, 'activated_by_user_id' => $administrator->id]);
            $this->approvalService->complete($grant->approvalWork, $administrator, ApprovalWorkStatus::Approved);
            $this->recordEvent($grant, $administrator, SourceAuthorizationGrantEventType::Activated, SourceAuthorizationGrantStatus::Review, SourceAuthorizationGrantStatus::Active, 'Grant activated after review.');
        });

        return $grant->refresh();
    }

    public function expire(SourceAuthorizationGrant $grant, User $administrator): SourceAuthorizationGrant
    {
        Gate::forUser($administrator)->authorize('update', $grant);
        DB::transaction(function () use ($grant, $administrator): void {
            $this->transition($grant, SourceAuthorizationGrantStatus::Active, SourceAuthorizationGrantStatus::Expired, $administrator, SourceAuthorizationGrantEventType::Expired);
            $this->releaseImpact->flagForReview($grant);
        });

        return $grant->refresh();
    }

    public function revoke(SourceAuthorizationGrant $grant, User $administrator, string $reason): SourceAuthorizationGrant
    {
        Gate::forUser($administrator)->authorize('update', $grant);
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'A revocation reason is required.']);
        }
        DB::transaction(function () use ($grant, $administrator, $reason): void {
            $grant = SourceAuthorizationGrant::query()->lockForUpdate()->findOrFail($grant->id);
            $fromStatus = $this->statusOf($grant);
            if (! in_array($fromStatus, [SourceAuthorizationGrantStatus::Review, SourceAuthorizationGrantStatus::Active], true)) {
                throw SourceAuthorizationGrantTransitionException::invalid($grant, [SourceAuthorizationGrantStatus::Review, SourceAuthorizationGrantStatus::Active], $fromStatus);
            }
            $grant->update([
                'status' => SourceAuthorizationGrantStatus::Revoked,
                'revoked_by_user_id' => $administrator->id,
                'revocation_reason' => $reason,
            ]);
            $this->recordEvent($grant, $administrator, SourceAuthorizationGrantEventType::Revoked, $fromStatus, SourceAuthorizationGrantStatus::Revoked, $reason);
            $this->releaseImpact->flagForReview($grant);
        });

        return $grant->refresh();
    }

    public function supersede(SourceAuthorizationGrant $grant, SourceAuthorizationGrant $replacement, User $administrator, string $reason): SourceAuthorizationGrant
    {
        Gate::forUser($administrator)->authorize('update', $grant);
        Gate::forUser($administrator)->authorize('update', $replacement);
        DB::transaction(function () use ($grant, $replacement, $administrator, $reason): void {
            $grant = SourceAuthorizationGrant::query()->lockForUpdate()->findOrFail($grant->id);
            $replacement = SourceAuthorizationGrant::query()->lockForUpdate()->findOrFail($replacement->id);
            if ($grant->id === $replacement->id) {
                throw ValidationException::withMessages(['replacement_id' => 'A grant cannot supersede itself.']);
            }
            $fromStatus = $this->statusOf($grant);
            if (! in_array($fromStatus, [SourceAuthorizationGrantStatus::Active, SourceAuthorizationGrantStatus::Expired], true)) {
                throw SourceAuthorizationGrantTransitionException::invalid($grant, [SourceAuthorizationGrantStatus::Active, SourceAuthorizationGrantStatus::Expired], $fromStatus);
            }
            if ($this->statusOf($replacement) !== SourceAuthorizationGrantStatus::Draft) {
                throw SourceAuthorizationGrantTransitionException::invalid($replacement, SourceAuthorizationGrantStatus::Draft, $this->statusOf($replacement));
            }
            if ($replacement->getAttribute('data_source_id') !== $grant->getAttribute('data_source_id')) {
                throw ValidationException::withMessages(['replacement_id' => 'The replacement grant must retain the same data source.']);
            }
            $grant->update(['status' => SourceAuthorizationGrantStatus::Superseded, 'superseded_by_id' => $replacement->id]);
            $this->recordEvent($grant, $administrator, SourceAuthorizationGrantEventType::Superseded, $fromStatus, SourceAuthorizationGrantStatus::Superseded, $reason, $replacement->id);
            $this->releaseImpact->flagForReview($grant);
        });

        return $grant->refresh();
    }

    /**
     * @param  array<string, mixed>  $request
     */
    public function authorize(User $actor, array $request): SourceAuthorizationGrant
    {
        $request = Validator::make($request, [
            'grant_id' => ['required', 'integer'],
            'concept' => ['required', 'string', 'max:255'],
            'period' => ['required', 'string', 'max:50'],
            'geography' => ['required', 'string', Rule::when(($request['geography'] ?? null) !== '*', Rule::exists('geographies', 'code')->where('country_code', config('health_financing.instance.country_code'))->where('is_active', true))],
            'operation' => ['required', 'string', Rule::in(config('health_financing.source_authorization.operations'))],
        ])->validate();
        if ($actor->country_code !== config('health_financing.instance.country_code')) {
            throw new AuthorizationException('The actor is outside the Ethiopia scope.');
        }
        $concept = $request['concept'];
        $period = $request['period'];
        $geography = $request['geography'];
        $operation = $request['operation'];
        $grant = SourceAuthorizationGrant::query()
            ->whereKey($request['grant_id'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', SourceAuthorizationGrantStatus::Active->value)
            ->where('effective_from', '<=', now())
            ->where(function ($query) {
                $query->whereNull('effective_until')->orWhere('effective_until', '>=', now());
            })
            ->with('sourceOwner')
            ->lockForUpdate()
            ->first();

        $concepts = $grant?->getAttribute('concepts');
        $periods = $grant?->getAttribute('periods');
        $geographies = $grant?->getAttribute('geographies');
        $operations = $grant?->getAttribute('operations');

        if ($grant === null
            || $grant->sourceOwner?->getAttribute('country_code') !== config('health_financing.instance.country_code')
            || ! $grant->authorizedUsers()->whereKey($actor->id)->exists()
            || (! $grant->source_wide && (! is_array($concepts) || ! in_array($concept, $concepts, true)))
            || (! $grant->source_wide && (! is_array($periods) || ! in_array($period, $periods, true)))
            || (! $grant->source_wide && (! is_array($geographies) || ! in_array($geography, $geographies, true)))
            || ! is_array($operations) || ! in_array($operation, $operations, true)
            || $this->isUseWithdrawn($request['grant_id'], compact('concept', 'period', 'geography'), $operation)) {
            throw new AuthorizationException('No valid Ethiopia source authorization grant covers this request.');
        }

        return $grant;
    }

    /**
     * Authorization seam for issue #25: call this before creating a staged submission.
     *
     * @param  array{grant_id: int, concept: string, period: string, geography: string}  $request
     */
    public function authorizeForStaging(User $actor, array $request): SourceAuthorizationGrant
    {
        return $this->authorize($actor, [...$request, 'operation' => 'staging']);
    }

    /**
     * @param  array{grant_id: int, concept: string, period: string, geography: string}  $request
     */
    /**
     * @param  array{grant_id: int, concept: string, period: string, geography: string}  $request
     */
    public function authorizeForTransformation(User $actor, array $request): SourceAuthorizationGrant
    {
        return $this->authorize($actor, [...$request, 'operation' => 'transformation']);
    }

    private function transition(SourceAuthorizationGrant $grant, SourceAuthorizationGrantStatus $fromStatus, SourceAuthorizationGrantStatus $toStatus, User $administrator, SourceAuthorizationGrantEventType $eventType): void
    {
        DB::transaction(function () use ($grant, $fromStatus, $toStatus, $administrator, $eventType): void {
            $grant = SourceAuthorizationGrant::query()->lockForUpdate()->findOrFail($grant->id);
            $this->assertStatus($grant, $fromStatus);
            $grant->update(['status' => $toStatus, 'reviewed_by_user_id' => $toStatus === SourceAuthorizationGrantStatus::Review ? $administrator->id : $grant->reviewed_by_user_id]);
            $this->recordEvent($grant, $administrator, $eventType, $fromStatus, $toStatus, null);
        });
    }

    private function assertStatus(SourceAuthorizationGrant $grant, SourceAuthorizationGrantStatus $expectedStatus): void
    {
        $actualStatus = $this->statusOf($grant);

        if ($actualStatus !== $expectedStatus) {
            throw SourceAuthorizationGrantTransitionException::invalid($grant, $expectedStatus, $actualStatus);
        }
    }

    private function statusOf(SourceAuthorizationGrant $grant): SourceAuthorizationGrantStatus
    {
        return SourceAuthorizationGrantStatus::from((string) $grant->getRawOriginal('status'));
    }

    private function recordEvent(
        SourceAuthorizationGrant $grant,
        User $administrator,
        SourceAuthorizationGrantEventType $eventType,
        ?SourceAuthorizationGrantStatus $fromStatus,
        ?SourceAuthorizationGrantStatus $toStatus,
        ?string $reason,
        ?int $supersededById = null,
    ): void {
        SourceAuthorizationGrantEvent::create([
            'source_authorization_grant_id' => $grant->id,
            'source_owner_id' => $grant->source_owner_id,
            'actor_user_id' => $administrator->id,
            'country_code' => $grant->country_code,
            'event_type' => $eventType->value,
            'from_status' => $fromStatus?->value,
            'to_status' => $toStatus?->value,
            'reason' => $reason,
            'superseded_by_id' => $supersededById,
        ]);
    }
}
