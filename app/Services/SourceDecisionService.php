<?php

namespace App\Services;

use App\Enums\ApprovalWorkStatus;
use App\Enums\SourceAuthorizationGrantStatus;
use App\Enums\SourceDecisionCandidateClassification;
use App\Enums\SourceDecisionDiscrepancyType;
use App\Enums\SourceDecisionStatus;
use App\Models\AccountingRound;
use App\Models\ApprovalWork;
use App\Models\DomainConcept;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceDecision;
use App\Models\SourceDecisionCandidate;
use App\Models\SourceOwner;
use App\Models\SourceRow;
use App\Models\StagedSource;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SourceDecisionService
{
    public function __construct(
        private readonly ApprovalService $approvalService,
    ) {}

    /**
     * @return Collection<int, array{id: int, concept: string, concept_name: string, period: string, geography: string, unit: string, candidate_count: int}>
     */
    public function availableScopes(?int $accountingRoundId = null): Collection
    {
        $query = SourceRow::query()
            ->where('country_code', config('health_financing.instance.country_code'));

        if ($accountingRoundId !== null) {
            $round = AccountingRound::query()
                ->where('country_code', config('health_financing.instance.country_code'))
                ->where('status', 'OPEN')
                ->find($accountingRoundId);

            if ($round === null) {
                return collect();
            }

            $query->whereIn('period', $round->periods()->pluck('label'));
        }

        $scopes = $query
            ->selectRaw('MIN(id) as id, concept, period, geography, unit, COUNT(DISTINCT staged_source_id) as candidate_count')
            ->groupBy('concept', 'period', 'geography', 'unit')
            ->orderBy('concept')
            ->orderBy('period')
            ->orderBy('geography')
            ->get();
        $conceptNames = DomainConcept::query()
            ->whereIn('code', $scopes->pluck('concept')->unique())
            ->pluck('name', 'code');

        return $scopes->map(fn (SourceRow $scope): array => [
            'id' => $scope->id,
            'concept' => $scope->concept,
            'concept_name' => (string) ($conceptNames[$scope->concept] ?? str($scope->concept)->replace('_', ' ')->headline()),
            'period' => $scope->period,
            'geography' => $scope->geography,
            'unit' => $scope->unit,
            'candidate_count' => (int) $scope->getAttribute('candidate_count'),
        ])->values();
    }

    /** @return Collection<int, StagedSource> */
    public function candidateSourcesForScope(?int $scopeSourceRowId): Collection
    {
        if ($scopeSourceRowId === null) {
            return collect();
        }

        $scope = $this->findScope($scopeSourceRowId);

        if ($scope === null) {
            return collect();
        }

        return $this->candidateSourceQuery($scope)
            ->latest('staged_at')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $reviewer, array $attributes): SourceDecision
    {
        Gate::forUser($reviewer)->authorize('create', SourceDecision::class);
        $validated = validator($attributes, [
            'scope_source_row_id' => ['required', 'integer'],
            'concept' => ['prohibited'],
            'accounting_round_id' => ['nullable', 'integer'],
            'period' => ['prohibited'],
            'geography' => ['prohibited'],
            'staged_source_ids' => ['required', 'array', 'min:1'],
            'staged_source_ids.*' => ['required', 'integer'],
            'assessments' => ['array'],
            'assessments.*' => ['array'],
            'assessments.*.authority' => ['nullable', 'in:high,medium,low'],
            'assessments.*.authorization' => ['nullable', 'in:high,medium,low'],
            'assessments.*.fit' => ['nullable', 'in:high,medium,low'],
            'assessments.*.method' => ['nullable', 'in:high,medium,low'],
            'assessments.*.completeness' => ['nullable', 'in:high,medium,low'],
            'assessments.*.type' => ['nullable', 'in:high,medium,low'],
            'assessments.*.uncertainty' => ['nullable', 'in:high,medium,low'],
            'assessments.*.timeliness' => ['nullable', 'in:high,medium,low'],
            'assessments.*.reproducibility' => ['nullable', 'in:high,medium,low'],
            'assessments.*.discrepancy_type' => ['nullable', 'string'],
            'assessments.*.notes' => ['nullable', 'string', 'max:5000'],
            'assessments.*.value' => ['prohibited'],
            'discrepancy_type' => ['required', 'string'],
            'decision_notes' => ['nullable', 'string', 'max:5000'],
            'limitations' => ['nullable', 'string', 'max:5000'],
            'dissent' => ['nullable', 'string', 'max:5000'],
        ])->validate();
        $scope = $this->findScope($validated['scope_source_row_id']);
        if ($scope === null) {
            throw ValidationException::withMessages(['scope_source_row_id' => 'Select a decision scope from the available staged source evidence.']);
        }
        $round = null;
        if ($validated['accounting_round_id'] ?? null) {
            $round = AccountingRound::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($validated['accounting_round_id']);
            if ($round->getRawOriginal('status') !== 'OPEN' || ! $round->periods()->where('label', $scope->period)->exists()) {
                throw ValidationException::withMessages(['accounting_round_id' => 'The selected accounting round must be open and declare the decision period.']);
            }
        }
        $sources = $this->candidateSourceQuery($scope)
            ->whereIn('id', $validated['staged_source_ids'])
            ->get();
        if ($sources->count() !== count(array_unique($validated['staged_source_ids']))) {
            throw ValidationException::withMessages(['staged_source_ids' => 'Every candidate must contain staged source rows for the selected concept, period, geography, and unit.']);
        }

        return DB::transaction(function () use ($reviewer, $validated, $sources, $round, $scope): SourceDecision {
            $decision = SourceDecision::create([
                'decision_id' => (string) Str::uuid(),
                'country_code' => config('health_financing.instance.country_code'),
                'accounting_round_id' => $round?->id,
                'concept' => $scope->concept,
                'period' => $scope->period,
                'geography' => $scope->geography,
                'status' => SourceDecisionStatus::Draft,
                'created_by_user_id' => $reviewer->id,
                'reviewer_user_id' => $reviewer->id,
                'version' => 'source-decision-v1',
                'discrepancy_type' => SourceDecisionDiscrepancyType::from($validated['discrepancy_type']),
                'decision_notes' => $validated['decision_notes'] ?? null,
                'limitations' => $validated['limitations'] ?? null,
                'dissent' => $validated['dissent'] ?? null,
            ]);
            foreach ($sources as $source) {
                $assessment = Arr::except(($validated['assessments'] ?? [])[$source->id] ?? [], ['value']);
                $singleRow = $source->rows->count() === 1 ? $source->rows->first() : null;
                SourceDecisionCandidate::create([
                    'source_decision_id' => $decision->id,
                    'staged_source_id' => $source->id,
                    'classification' => SourceDecisionCandidateClassification::Candidate,
                    'value_snapshot' => [
                        'value' => $singleRow?->value,
                        'unit' => $singleRow?->unit,
                        'rows' => $source->rows->map(fn (SourceRow $row): array => [
                            'source_row_id' => $row->source_row_id,
                            'source_code' => $row->source_code,
                            'source_label' => $row->source_label,
                            'value' => $row->value,
                            'unit' => $row->unit,
                            'payload_locator' => $row->payload_locator,
                        ])->all(),
                    ],
                    'assessment' => $assessment,
                    'discrepancy_type' => SourceDecisionDiscrepancyType::tryFrom((string) ($assessment['discrepancy_type'] ?? '')) ?? SourceDecisionDiscrepancyType::from($validated['discrepancy_type']),
                    'assessment_notes' => $assessment['notes'] ?? null,
                ]);
            }

            return $decision->load('candidates.stagedSource');
        });
    }

    private function findScope(int $scopeSourceRowId): ?SourceRow
    {
        return SourceRow::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->find($scopeSourceRowId);
    }

    /** @return Builder<StagedSource> */
    private function candidateSourceQuery(SourceRow $scope): Builder
    {
        $constrainRows = function ($query) use ($scope): void {
            $query->where('concept', $scope->concept)
                ->where('period', $scope->period)
                ->where('geography', $scope->geography)
                ->where('unit', $scope->unit);
        };

        return StagedSource::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->whereHas('rows', $constrainRows)
            ->with([
                'submission',
                'dataSource.provider',
                'rows' => function ($query) use ($constrainRows): void {
                    $constrainRows($query);
                    $query->orderBy('id');
                },
            ]);
    }

    public function submitForReview(SourceDecision $decision, User $reviewer): SourceDecision
    {
        Gate::forUser($reviewer)->authorize('update', $decision);

        return DB::transaction(function () use ($decision, $reviewer): SourceDecision {
            $decision = SourceDecision::query()->lockForUpdate()->with('candidates')->findOrFail($decision->id);
            if ($decision->getRawOriginal('status') !== SourceDecisionStatus::Draft->value) {
                throw ValidationException::withMessages(['decision' => 'Only draft source decisions can be submitted for review.']);
            }
            $this->validateAssessments($decision);
            $work = ApprovalWork::create([
                'work_type' => 'source',
                'owner_id' => $decision->created_by_user_id,
                'country_code' => $decision->country_code,
                'subject_type' => $decision->getMorphClass(),
                'subject_id' => $decision->id,
                'action' => 'approve:source',
                'submitted_by_user_id' => $reviewer->id,
            ]);
            $decision->update(['status' => SourceDecisionStatus::Review, 'approval_work_id' => $work->id]);

            return $decision->refresh();
        });
    }

    /**
     * @param  array{outcome: string, selected_staged_source_id?: int|null, corroborating_staged_source_ids?: array<int>, blocked_reason?: string|null}  $attributes
     */
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateDraft(SourceDecision $decision, User $reviewer, array $attributes): SourceDecision
    {
        Gate::forUser($reviewer)->authorize('update', $decision);
        $validated = validator($attributes, [
            'assessments' => ['array'],
            'assessments.*' => ['array'],
            'assessments.*.authority' => ['nullable', 'in:high,medium,low'],
            'assessments.*.authorization' => ['nullable', 'in:high,medium,low'],
            'assessments.*.fit' => ['nullable', 'in:high,medium,low'],
            'assessments.*.method' => ['nullable', 'in:high,medium,low'],
            'assessments.*.completeness' => ['nullable', 'in:high,medium,low'],
            'assessments.*.type' => ['nullable', 'in:high,medium,low'],
            'assessments.*.uncertainty' => ['nullable', 'in:high,medium,low'],
            'assessments.*.timeliness' => ['nullable', 'in:high,medium,low'],
            'assessments.*.reproducibility' => ['nullable', 'in:high,medium,low'],
            'assessments.*.discrepancy_type' => ['nullable', 'string'],
            'assessments.*.notes' => ['nullable', 'string', 'max:5000'],
            'decision_notes' => ['nullable', 'string', 'max:5000'],
            'limitations' => ['nullable', 'string', 'max:5000'],
            'dissent' => ['nullable', 'string', 'max:5000'],
        ])->validate();

        return DB::transaction(function () use ($decision, $validated): SourceDecision {
            $decision = SourceDecision::query()->lockForUpdate()->with('candidates')->findOrFail($decision->id);
            if ($decision->getRawOriginal('status') !== SourceDecisionStatus::Draft->value) {
                throw ValidationException::withMessages(['decision' => 'Only draft source decisions can be edited.']);
            }

            foreach ($decision->candidates as $candidate) {
                $assessment = Arr::except(($validated['assessments'] ?? [])[$candidate->staged_source_id] ?? [], ['value']);
                $candidate->update([
                    'assessment' => $assessment,
                    'discrepancy_type' => SourceDecisionDiscrepancyType::tryFrom((string) ($assessment['discrepancy_type'] ?? '')) ?? $decision->discrepancy_type,
                    'assessment_notes' => $assessment['notes'] ?? null,
                ]);
            }

            $decision->update([
                'decision_notes' => $validated['decision_notes'] ?? null,
                'limitations' => $validated['limitations'] ?? null,
                'dissent' => $validated['dissent'] ?? null,
            ]);

            return $decision->refresh()->load('candidates.stagedSource');
        });
    }

    public function decide(SourceDecision $decision, User $approver, array $attributes): SourceDecision
    {
        Gate::forUser($approver)->authorize('update', $decision);
        $outcome = $attributes['outcome'];
        $selectedId = $attributes['selected_staged_source_id'] ?? null;
        $corroboratingIds = $attributes['corroborating_staged_source_ids'] ?? [];
        if ($outcome === 'approved') {
            $status = SourceDecisionStatus::Approved;
        } elseif ($outcome === 'blocked' && filled($attributes['blocked_reason'] ?? null)) {
            $status = SourceDecisionStatus::Blocked;
        } else {
            throw ValidationException::withMessages(['outcome' => 'Choose a source of record or provide a blocking reason.']);
        }

        return DB::transaction(function () use ($decision, $approver, $selectedId, $status, $attributes, $corroboratingIds): SourceDecision {
            $decision = SourceDecision::query()->lockForUpdate()->with('candidates.stagedSource')->findOrFail($decision->id);
            if ($decision->getRawOriginal('status') !== SourceDecisionStatus::Review->value || $decision->approval_work_id === null) {
                throw ValidationException::withMessages(['decision' => 'Only source decisions under review can be finalized.']);
            }
            $this->approvalService->check($approver, ['work_id' => $decision->approval_work_id, 'action' => 'approve:source']);
            if ($status === SourceDecisionStatus::Approved) {
                if ($selectedId === null || ! $decision->candidates()->where('staged_source_id', $selectedId)->exists()) {
                    throw ValidationException::withMessages(['selected_staged_source_id' => 'Select exactly one candidate as the source of record.']);
                }
                if (in_array($selectedId, $corroboratingIds, true) || $decision->candidates()->whereIn('staged_source_id', $corroboratingIds)->count() !== count(array_unique($corroboratingIds))) {
                    throw ValidationException::withMessages(['corroborating_staged_source_ids' => 'Corroborating sources must be distinct candidates from the selected source.']);
                }
                /** @var SourceDecisionCandidate $selectedCandidate */
                $selectedCandidate = $decision->candidates->firstWhere('staged_source_id', $selectedId);
                /** @var StagedSource $selectedStagedSource */
                $selectedStagedSource = $selectedCandidate->stagedSource;
                $this->assertCurrentAuthorization($selectedStagedSource);
                $decision->candidates()->update(['classification' => SourceDecisionCandidateClassification::Rejected]);
                $decision->candidates()->where('staged_source_id', $selectedId)->update(['classification' => SourceDecisionCandidateClassification::Selected]);
                $decision->candidates()->whereIn('staged_source_id', $corroboratingIds)->update(['classification' => SourceDecisionCandidateClassification::Corroborating]);
            }
            $decision->update([
                'status' => $status,
                'selected_staged_source_id' => $status === SourceDecisionStatus::Approved ? $selectedId : null,
                'approver_user_id' => $approver->id,
                'blocked_reason' => $status === SourceDecisionStatus::Blocked ? $attributes['blocked_reason'] : null,
                'decided_at' => now(),
            ]);
            $this->approvalService->complete($decision->approvalWork, $approver, $status === SourceDecisionStatus::Approved ? ApprovalWorkStatus::Approved : ApprovalWorkStatus::Rejected, $status === SourceDecisionStatus::Blocked ? $attributes['blocked_reason'] : null);

            return $decision->refresh();
        });
    }

    private function validateAssessments(SourceDecision $decision): void
    {
        $criteria = ['authority', 'authorization', 'fit', 'method', 'completeness', 'type', 'uncertainty', 'timeliness', 'reproducibility'];
        $missing = [];

        foreach ($decision->candidates as $candidate) {
            foreach ($criteria as $criterion) {
                if (! in_array($candidate->assessment[$criterion] ?? null, ['high', 'medium', 'low'], true)) {
                    $missing[] = $candidate->staged_source_id.': '.str($criterion)->headline();
                }
            }
        }

        if ($missing !== []) {
            throw ValidationException::withMessages(['assessments' => 'Complete the missing candidate assessments: '.implode(', ', $missing).'.']);
        }
    }

    private function assertCurrentAuthorization(StagedSource $source): void
    {
        $grant = SourceAuthorizationGrant::query()->with('sourceOwner')->find($source->source_authorization_grant_id);
        $effectiveFrom = $grant?->getAttribute('effective_from');
        $effectiveUntil = $grant?->getAttribute('effective_until');
        $ownerCountry = $grant === null ? null : SourceOwner::query()->whereKey($grant->source_owner_id)->value('country_code');
        if ($grant === null || $grant->getRawOriginal('status') !== SourceAuthorizationGrantStatus::Active->value || $effectiveFrom instanceof \DateTimeInterface && CarbonImmutable::instance($effectiveFrom)->isFuture() || $effectiveUntil instanceof \DateTimeInterface && CarbonImmutable::instance($effectiveUntil)->isPast() || $ownerCountry !== config('health_financing.instance.country_code')) {
            throw ValidationException::withMessages(['selected_staged_source_id' => 'The selected source authorization is no longer active.']);
        }
    }
}
