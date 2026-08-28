<?php

namespace App\Services;

use App\Enums\ApprovalWorkStatus;
use App\Enums\SourceAuthorizationGrantStatus;
use App\Enums\SourceDecisionCandidateClassification;
use App\Enums\SourceDecisionDiscrepancyType;
use App\Enums\SourceDecisionStatus;
use App\Models\AccountingRound;
use App\Models\ApprovalWork;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceDecision;
use App\Models\SourceDecisionCandidate;
use App\Models\SourceOwner;
use App\Models\StagedSource;
use App\Models\User;
use Carbon\CarbonImmutable;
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
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $reviewer, array $attributes): SourceDecision
    {
        Gate::forUser($reviewer)->authorize('create', SourceDecision::class);
        $validated = validator($attributes, [
            'concept' => ['required', 'string', 'max:255'],
            'accounting_round_id' => ['nullable', 'integer'],
            'period' => ['required', 'string', 'max:50'],
            'geography' => ['required', 'string', 'max:100'],
            'staged_source_ids' => ['required', 'array', 'min:1'],
            'staged_source_ids.*' => ['required', 'integer'],
            'assessments' => ['array'],
            'discrepancy_type' => ['required', 'string'],
            'decision_notes' => ['nullable', 'string', 'max:5000'],
            'limitations' => ['nullable', 'string', 'max:5000'],
            'dissent' => ['nullable', 'string', 'max:5000'],
        ])->validate();
        $round = null;
        if ($validated['accounting_round_id'] ?? null) {
            $round = AccountingRound::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($validated['accounting_round_id']);
            if ($round->getRawOriginal('status') !== 'OPEN' || ! $round->periods()->where('label', $validated['period'])->exists()) {
                throw ValidationException::withMessages(['accounting_round_id' => 'The selected accounting round must be open and declare the decision period.']);
            }
        }
        $sources = StagedSource::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->whereIn('id', $validated['staged_source_ids'])
            ->get();
        if ($sources->count() !== count(array_unique($validated['staged_source_ids']))) {
            throw ValidationException::withMessages(['staged_source_ids' => 'Every candidate must be an Ethiopia-scoped staged source.']);
        }
        foreach ($sources as $source) {
            $payloadManifest = $source->getAttribute('payload_manifest');
            $payloadManifest = is_array($payloadManifest) ? $payloadManifest : [];
            $metadata = is_array($payloadManifest['metadata'] ?? null) ? $payloadManifest['metadata'] : [];
            $concepts = $metadata['concepts'] ?? [];
            if (! is_array($concepts) || ! in_array($validated['concept'], $concepts, true) || ($metadata['period'] ?? null) !== $validated['period'] || ($metadata['geography'] ?? null) !== $validated['geography']) {
                throw ValidationException::withMessages(['staged_source_ids' => 'Every candidate must cover the requested concept, period, and geography.']);
            }
        }

        return DB::transaction(function () use ($reviewer, $validated, $sources, $round): SourceDecision {
            $decision = SourceDecision::create([
                'decision_id' => (string) Str::uuid(),
                'country_code' => config('health_financing.instance.country_code'),
                'accounting_round_id' => $round?->id,
                'concept' => $validated['concept'],
                'period' => $validated['period'],
                'geography' => $validated['geography'],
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
                $assessment = $validated['assessments'][$source->id] ?? [];
                $payloadManifest = $source->getAttribute('payload_manifest');
                $payloadManifest = is_array($payloadManifest) ? $payloadManifest : [];
                $metadata = is_array($payloadManifest['metadata'] ?? null) ? $payloadManifest['metadata'] : [];
                SourceDecisionCandidate::create([
                    'source_decision_id' => $decision->id,
                    'staged_source_id' => $source->id,
                    'classification' => SourceDecisionCandidateClassification::Candidate,
                    'value_snapshot' => ['value' => $assessment['value'] ?? ($metadata['value'] ?? null), 'unit' => $metadata['units'] ?? null],
                    'assessment' => $assessment,
                    'discrepancy_type' => SourceDecisionDiscrepancyType::tryFrom((string) ($assessment['discrepancy_type'] ?? '')) ?? SourceDecisionDiscrepancyType::from($validated['discrepancy_type']),
                    'assessment_notes' => $assessment['notes'] ?? null,
                ]);
            }

            return $decision->load('candidates.stagedSource');
        });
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
        foreach ($decision->candidates as $candidate) {
            foreach ($criteria as $criterion) {
                if (! in_array($candidate->assessment[$criterion] ?? null, ['high', 'medium', 'low'], true)) {
                    throw ValidationException::withMessages(['assessments' => 'Every candidate must have a high, medium, or low assessment for '.$criterion.'.']);
                }
            }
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
