<?php

namespace App\Services;

use App\Enums\ApprovalWorkStatus;
use App\Enums\CanonicalShaFactType;
use App\Enums\ExpenditureType;
use App\Enums\SourceMappingRuleStatus;
use App\Enums\SourceRowExclusionStatus;
use App\Enums\SourceRowStatus;
use App\Models\AccountingRound;
use App\Models\ApprovalWork;
use App\Models\CanonicalShaFact;
use App\Models\DataSource;
use App\Models\IchaClassification;
use App\Models\ReportingPeriod;
use App\Models\SourceDecision;
use App\Models\SourceMappingRule;
use App\Models\SourceRow;
use App\Models\SourceRowExclusion;
use App\Models\StagedSource;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CrossWalkService
{
    public function __construct(private readonly SourceAuthorizationGrantService $grantService) {}

    public function createRule(User $reviewer, array $attributes): SourceMappingRule
    {
        Gate::forUser($reviewer)->authorize('create', SourceMappingRule::class);
        $validated = validator($attributes, [
            'source_system' => ['required', 'string', 'max:255'],
            'data_source_id' => ['required', 'integer', 'exists:data_sources,id'],
            'source_code' => ['nullable', 'string', 'max:255'],
            'source_label' => ['required', 'string', 'max:255'],
            'source_classification' => ['nullable', 'string', 'max:100'],
            'source_classification_version' => ['nullable', 'string', 'max:100'],
            'icha_dimensions' => ['required', 'array', 'min:1'],
            'icha_classification_versions' => ['required', 'array', 'min:1'],
            'expenditure_type' => ['required', Rule::enum(ExpenditureType::class)],
            'split_ratio' => ['required', 'numeric', 'gt:0', 'lte:1'],
            'split_basis' => ['nullable', 'string', 'max:2000'],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date', 'after:effective_from'],
            'data_period' => ['nullable', 'string', 'max:50'],
        ])->validate();

        $dataPeriod = $validated['data_period'] ?? null;
        unset($validated['data_period']);

        if (filled($dataPeriod)) {
            [$periodStart, $periodEnd] = $this->periodBounds((string) $dataPeriod);
            $effectiveFrom = filled($validated['effective_from'] ?? null) ? CarbonImmutable::parse($validated['effective_from']) : null;
            $effectiveUntil = filled($validated['effective_until'] ?? null) ? CarbonImmutable::parse($validated['effective_until']) : null;

            if (($effectiveFrom !== null && $effectiveFrom->isAfter($periodStart)) || ($effectiveUntil !== null && $effectiveUntil->isBefore($periodEnd))) {
                throw ValidationException::withMessages([
                    'effectiveFrom' => 'The mapping effective dates do not cover dataset period '.$dataPeriod.'. Leave the dates blank or choose a range that includes the dataset period.',
                ]);
            }
        }
        [$validated['icha_dimensions'], $validated['icha_classification_versions']] = $this->validatedIchaTargets(
            $validated['icha_dimensions'],
            $validated['icha_classification_versions'],
        );
        $this->validateSourceClassification($validated);
        unset($validated['icha_dimensions']['expenditure_type']);
        $dataSource = DataSource::query()->findOrFail($validated['data_source_id']);
        if ($dataSource->country_code !== config('health_financing.instance.country_code') || $dataSource->status !== 'ACTIVE' || $dataSource->code !== strtoupper($validated['source_system'])) {
            throw ValidationException::withMessages(['data_source_id' => 'The data source must be an active Ethiopia source matching the source system.']);
        }
        if ((float) $validated['split_ratio'] < 1 && ! filled($validated['split_basis'] ?? null)) {
            throw ValidationException::withMessages(['split_basis' => 'A split basis is required for apportioned mappings.']);
        }

        return SourceMappingRule::create([
            ...$validated,
            'rule_id' => (string) Str::uuid(),
            'country_code' => config('health_financing.instance.country_code'),
            'status' => SourceMappingRuleStatus::Draft,
            'expenditure_type' => $validated['expenditure_type'],
            'version' => 'cross-walk-v1',
            'created_by_user_id' => $reviewer->id,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    public function updateDraftRule(SourceMappingRule $rule, User $reviewer, array $attributes): SourceMappingRule
    {
        Gate::forUser($reviewer)->authorize('update', $rule);

        if ($rule->getRawOriginal('status') !== SourceMappingRuleStatus::Draft->value) {
            throw ValidationException::withMessages(['rule' => 'Only draft mapping rules can be edited.']);
        }

        $validated = validator($attributes, [
            'icha_dimensions' => ['required', 'array', 'min:1'],
            'icha_classification_versions' => ['required', 'array', 'min:1'],
            'source_classification' => ['nullable', 'string', 'max:100'],
            'source_classification_version' => ['nullable', 'string', 'max:100'],
            'expenditure_type' => ['required', Rule::enum(ExpenditureType::class)],
            'split_ratio' => ['required', 'numeric', 'gt:0', 'lte:1'],
            'split_basis' => ['nullable', 'string', 'max:2000'],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date', 'after:effective_from'],
        ])->validate();

        [$validated['icha_dimensions'], $validated['icha_classification_versions']] = $this->validatedIchaTargets(
            $validated['icha_dimensions'],
            $validated['icha_classification_versions'],
        );
        $this->validateSourceClassification($validated);

        $rule->update($validated);

        return $rule->refresh();
    }

    /**
     * @param  array<string, string>  $dimensions
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private function validatedIchaTargets(array $dimensions, array $versions): array
    {
        $validatedDimensions = [];
        $validatedVersions = [];

        foreach ($dimensions as $dimension => $code) {
            if (! filled($code)) {
                continue;
            }
            $dimension = strtoupper((string) $dimension);
            $version = $versions[$dimension] ?? null;
            if (! filled($version)) {
                throw ValidationException::withMessages(["icha_classification_versions.{$dimension}" => "Select the target {$dimension} classification version."]);
            }

            $classification = IchaClassification::query()
                ->where('dimension', $dimension)
                ->where('version', $version)
                ->where('verification_status', 'VERIFIED')
                ->with(['codes' => fn ($query) => $query->where('code', $code)->where('is_selectable', true)])
                ->whereHas('codes', fn ($query) => $query->where('code', $code)->where('is_selectable', true))
                ->first();
            if ($classification === null || $classification->codes->isEmpty()) {
                throw ValidationException::withMessages(["icha_dimensions.{$dimension}" => "The {$dimension} code is not in a verified classification reference list."]);
            }

            $validatedDimensions[$dimension] = (string) $code;
            $validatedVersions[$dimension] = $classification->version;
        }

        if ($validatedDimensions === []) {
            throw ValidationException::withMessages(['icha_dimensions' => 'Select at least one verified health-account classification code.']);
        }

        return [$validatedDimensions, $validatedVersions];
    }

    public function approveRule(SourceMappingRule $rule, User $reviewer): SourceMappingRule
    {
        Gate::forUser($reviewer)->authorize('update', $rule);
        if ($reviewer->activeApprovalAssignmentFor('approve:mapping') === null) {
            throw new AuthorizationException('The approver role is not authorized for mapping approval.');
        }
        if ($rule->getRawOriginal('status') !== SourceMappingRuleStatus::Draft->value) {
            throw ValidationException::withMessages(['rule' => 'Only draft mapping rules can be approved.']);
        }
        if ($rule->created_by_user_id === $reviewer->id && config('health_financing.governance.allow_self_approval') !== true) {
            throw new AuthorizationException('Self-approval of mapping rules is not permitted.');
        }
        $rule->update(['status' => SourceMappingRuleStatus::Approved, 'approved_by_user_id' => $reviewer->id]);

        return $rule->refresh();
    }

    /** @param array<string, mixed> $attributes */
    public function createExclusion(SourceRow $row, User $reviewer, array $attributes): SourceRowExclusion
    {
        Gate::forUser($reviewer)->authorize('viewAny', SourceMappingRule::class);
        $validated = validator($attributes, [
            'excluded_ratio' => ['required', 'numeric', 'gt:0', 'lte:1'],
            'reason_code' => ['required', 'in:OUTSIDE_SHA_HEALTHCARE_BOUNDARY'],
            'rationale' => ['required', 'string', 'max:5000'],
            'evidence_reference' => ['nullable', 'string', 'max:2048'],
        ])->validate();

        $this->assertRowCanBeResolved($row, (float) $validated['excluded_ratio']);

        return DB::transaction(function () use ($row, $reviewer, $validated): SourceRowExclusion {
            $exclusion = SourceRowExclusion::create([
                ...$validated,
                'source_row_id' => $row->id,
                'country_code' => $row->country_code,
                'status' => SourceRowExclusionStatus::Draft,
                'created_by_user_id' => $reviewer->id,
            ]);
            $work = ApprovalWork::create([
                'work_type' => 'review',
                'owner_id' => $reviewer->id,
                'country_code' => $row->country_code,
                'subject_type' => $exclusion->getMorphClass(),
                'subject_id' => $exclusion->id,
                'action' => 'approve:mapping',
                'submitted_by_user_id' => $reviewer->id,
            ]);
            $exclusion->update(['approval_work_id' => $work->id]);

            return $exclusion->refresh();
        });
    }

    public function approveExclusion(SourceRowExclusion $exclusion, User $reviewer): SourceRowExclusion
    {
        Gate::forUser($reviewer)->authorize('viewAny', SourceMappingRule::class);
        if ($reviewer->activeApprovalAssignmentFor('approve:mapping') === null) {
            throw new AuthorizationException('The approver role is not authorized for boundary exclusions.');
        }
        if ($exclusion->getRawOriginal('status') !== SourceRowExclusionStatus::Draft->value || $exclusion->approval_work_id === null) {
            throw ValidationException::withMessages(['exclusion' => 'Only draft boundary exclusions can be approved.']);
        }
        if ($exclusion->created_by_user_id === $reviewer->id && config('health_financing.governance.allow_self_approval') !== true) {
            throw new AuthorizationException('Self-approval of boundary exclusions is not permitted.');
        }
        $sourceRow = SourceRow::query()->findOrFail($exclusion->source_row_id);
        $this->assertRowCanBeResolved($sourceRow, (float) $exclusion->excluded_ratio, $exclusion->id);
        $exclusion->update(['status' => SourceRowExclusionStatus::Approved, 'approved_by_user_id' => $reviewer->id, 'decided_at' => now()]);
        $this->updateRowResolution(SourceRow::query()->findOrFail($sourceRow->id));
        $this->approvalService()->complete(ApprovalWork::query()->findOrFail($exclusion->approval_work_id), $reviewer, ApprovalWorkStatus::Approved);

        return $exclusion->refresh();
    }

    public function retireRule(SourceMappingRule $rule, User $reviewer): SourceMappingRule
    {
        Gate::forUser($reviewer)->authorize('update', $rule);
        if ($reviewer->activeApprovalAssignmentFor('approve:mapping') === null) {
            throw new AuthorizationException('The approver role is not authorized for mapping retirement.');
        }
        $rule->update(['status' => SourceMappingRuleStatus::Retired, 'retired_at' => now()]);

        return $rule->refresh();
    }

    /**
     * @return array{facts_created: int, rows_mapped: int, rows_skipped: int, errors: array<int, array{source_row_id: int, source_label: string, reason: string}>}
     */
    public function transformDataset(StagedSource $source, User $reviewer, AccountingRound $round): array
    {
        Gate::forUser($reviewer)->authorize('viewAny', SourceMappingRule::class);

        $source->load(['submission', 'rows']);
        $factsCreated = 0;
        $rowsMapped = 0;
        $errors = [];

        foreach ($source->rows->where('status', '!=', SourceRowStatus::Mapped) as $row) {
            $rules = SourceMappingRule::query()
                ->where('country_code', $source->country_code)
                ->where('status', SourceMappingRuleStatus::Approved)
                ->where('data_source_id', $source->getAttribute('data_source_id'))
                ->where('source_label', $row->source_label)
                ->where(function ($query) use ($row): void {
                    $query->whereNull('source_code')->orWhere('source_code', $row->source_code);
                })
                ->get()
                ->filter(fn (SourceMappingRule $rule): bool => $this->ruleCoversPeriod($rule, (string) $row->period))
                ->values();

            if ($rules->isEmpty()) {
                $errors[] = [
                    'source_row_id' => $row->id,
                    'source_label' => (string) $row->source_label,
                    'reason' => 'No approved cross-walk rule covers this source row and reporting period.',
                ];

                continue;
            }

            $rowFacts = 0;
            foreach ($rules as $rule) {
                try {
                    $fact = $this->mapRow($row->refresh(), $rule, $reviewer, $round);
                    if ($fact !== null) {
                        $rowFacts++;
                        $factsCreated++;
                    }
                } catch (AuthorizationException|ValidationException $exception) {
                    $errors[] = [
                        'source_row_id' => $row->id,
                        'source_label' => (string) $row->source_label,
                        'reason' => $exception->getMessage(),
                    ];

                    break;
                }

                if ($row->refresh()->getRawOriginal('status') === SourceRowStatus::Mapped->value) {
                    break;
                }
            }

            if ($row->refresh()->getRawOriginal('status') === SourceRowStatus::Mapped->value) {
                $rowsMapped++;
            } elseif ($rowFacts === 0 && ! collect($errors)->contains('source_row_id', $row->id)) {
                $errors[] = [
                    'source_row_id' => $row->id,
                    'source_label' => (string) $row->source_label,
                    'reason' => 'Approved rules were found but did not produce a canonical fact.',
                ];
            }
        }

        return [
            'facts_created' => $factsCreated,
            'rows_mapped' => $rowsMapped,
            'rows_skipped' => count($errors),
            'errors' => $errors,
        ];
    }

    public function mapRow(SourceRow $row, SourceMappingRule $rule, User $reviewer, AccountingRound $round): ?CanonicalShaFact
    {
        Gate::forUser($reviewer)->authorize('update', $rule);
        if ($rule->getRawOriginal('status') !== SourceMappingRuleStatus::Approved->value) {
            throw ValidationException::withMessages(['mapping' => 'Only unmapped rows and approved rules can be processed.']);
        }
        $source = StagedSource::query()->with('submission')->findOrFail($row->staged_source_id);
        if ($row->country_code !== config('health_financing.instance.country_code') || $source->country_code !== $row->country_code || $rule->country_code !== $row->country_code) {
            throw new AuthorizationException('Cross-walk records must share the Ethiopia country scope.');
        }
        if ($round->country_code !== $row->country_code || $round->getRawOriginal('status') !== 'OPEN' || ! $round->periods()->where('label', $row->period)->exists()) {
            throw ValidationException::withMessages(['round' => 'The source row must belong to the active accounting round country and reporting period.']);
        }
        $this->grantService->authorizeForTransformation($reviewer, [
            'grant_id' => $source->source_authorization_grant_id,
            'concept' => $row->concept,
            'period' => $row->period,
            'geography' => $row->geography,
        ]);
        [$periodStart, $periodEnd] = $this->periodBounds($row->period);
        if (($rule->effective_from !== null && $periodStart->isBefore($rule->effective_from)) || ($rule->effective_until !== null && $periodEnd->isAfter($rule->effective_until))) {
            $row->update(['status' => SourceRowStatus::Review, 'unmatched_reason' => 'The mapping rule is outside its effective period.']);

            return null;
        }
        $payloadManifest = $source->getAttribute('payload_manifest');
        $payloadManifest = is_array($payloadManifest) ? $payloadManifest : [];
        $metadata = is_array($payloadManifest['metadata'] ?? null) ? $payloadManifest['metadata'] : [];
        $sourceSystem = (string) ($metadata['source_system'] ?? '');
        $sourceMatches = $rule->getAttribute('data_source_id') !== null
            ? $source->getAttribute('data_source_id') === $rule->getAttribute('data_source_id')
            : $sourceSystem === $rule->source_system;
        if (! $sourceMatches || ($rule->source_code !== null && $row->source_code !== $rule->source_code) || $row->source_label !== $rule->source_label) {
            $row->update(['status' => SourceRowStatus::Review, 'unmatched_reason' => 'No approved rule matches the source system and label.']);

            return null;
        }
        $decision = SourceDecision::query()
            ->approved()
            ->where('selected_staged_source_id', $source->id)
            ->where('accounting_round_id', $round->id)
            ->where('concept', $row->concept)
            ->where('period', $row->period)
            ->where('geography', $row->geography)
            ->first();
        if ($decision === null) {
            throw ValidationException::withMessages(['source_decision' => 'An approved source decision is required before mapping this row.']);
        }

        $splitRatio = (float) $rule->split_ratio;

        return DB::transaction(function () use ($row, $rule, $source, $decision, $splitRatio, $reviewer): CanonicalShaFact {
            $lockedRow = SourceRow::query()->lockForUpdate()->findOrFail($row->id);
            $lockedRule = SourceMappingRule::query()->lockForUpdate()->findOrFail($rule->id);
            if ($lockedRule->getRawOriginal('status') !== SourceMappingRuleStatus::Approved->value) {
                throw ValidationException::withMessages(['mapping' => 'The mapping rule is no longer approved.']);
            }
            $this->grantService->authorizeForTransformation($reviewer, [
                'grant_id' => $source->source_authorization_grant_id,
                'concept' => $lockedRow->concept,
                'period' => $lockedRow->period,
                'geography' => $lockedRow->geography,
            ]);
            if (CanonicalShaFact::query()->where('source_row_id', $lockedRow->id)->where('mapping_rule_id', $lockedRule->id)->exists()) {
                throw ValidationException::withMessages(['mapping' => 'This mapping rule has already been applied to the source row.']);
            }
            $existingRatio = (float) CanonicalShaFact::query()->where('source_row_id', $lockedRow->id)->sum('split_ratio');
            if ($existingRatio + $splitRatio > 1) {
                throw ValidationException::withMessages(['split_ratio' => 'Mapping ratios for one source row cannot exceed 1.']);
            }

            $fact = CanonicalShaFact::create([
                'fact_id' => (string) Str::uuid(),
                'source_row_id' => $lockedRow->id,
                'staged_source_id' => $source->id,
                'mapping_rule_id' => $lockedRule->id,
                'country_code' => $lockedRow->country_code,
                'period' => $lockedRow->period,
                'geography' => $lockedRow->geography,
                'fact_type' => $splitRatio < 1 ? CanonicalShaFactType::Apportioned : CanonicalShaFactType::Observed,
                'value' => (float) $lockedRow->value * $splitRatio,
                'unit' => $lockedRow->unit,
                'icha_dimensions' => $lockedRule->icha_dimensions,
                'icha_classification_versions' => $lockedRule->icha_classification_versions,
                'expenditure_type' => $lockedRule->expenditure_type,
                'split_ratio' => $splitRatio,
                'split_basis' => $lockedRule->split_basis,
                'lineage' => [
                    'source_row_id' => $lockedRow->source_row_id,
                    'staged_source_id' => $source->staged_source_id,
                    'source_checksum' => $source->checksum,
                    'mapping_rule_id' => $lockedRule->rule_id,
                    'mapping_rule_version' => $lockedRule->version,
                    'source_classification' => $lockedRule->source_classification,
                    'source_classification_version' => $lockedRule->source_classification_version,
                    'icha_classification_versions' => $lockedRule->icha_classification_versions,
                    'source_decision_id' => $decision->decision_id,
                    'split_ratio' => $splitRatio,
                ],
            ]);
            $this->updateRowResolution($lockedRow);

            return $fact;
        });
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function periodBounds(string $period): array
    {
        $reportingPeriod = ReportingPeriod::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('label', $period)
            ->first();
        if ($reportingPeriod !== null) {
            return [CarbonImmutable::parse($reportingPeriod->starts_on)->startOfDay(), CarbonImmutable::parse($reportingPeriod->ends_on)->endOfDay()];
        }

        if (preg_match('/^(\d{4})/', $period, $matches) !== 1) {
            throw ValidationException::withMessages(['data_period' => 'The data period must match a reporting-period catalogue entry or begin with a four-digit calendar year.']);
        }

        $periodStart = CarbonImmutable::createFromFormat('Y-m-d', $matches[1].'-01-01')->startOfDay();

        return [$periodStart, $periodStart->endOfYear()];
    }

    /** @param array<string, mixed> $attributes */
    private function validateSourceClassification(array $attributes): void
    {
        if (array_key_exists('DIS', $attributes['icha_dimensions']) && (! filled($attributes['source_classification'] ?? null) || ! filled($attributes['source_classification_version'] ?? null))) {
            throw ValidationException::withMessages(['source_classification' => 'Disease mappings must identify the source classification and version.']);
        }
    }

    private function ruleCoversPeriod(SourceMappingRule $rule, string $period): bool
    {
        $periodDate = CarbonImmutable::createFromFormat('Y', substr($period, 0, 4))->startOfYear();

        return ($rule->effective_from === null || ! $periodDate->isBefore($rule->effective_from))
            && ($rule->effective_until === null || ! $periodDate->isAfter($rule->effective_until));
    }

    private function assertRowCanBeResolved(SourceRow $row, float $ratio, ?int $ignoreExclusionId = null): void
    {
        $mapped = (float) $row->canonicalFacts()->sum('split_ratio');
        $excluded = (float) $row->exclusions()
            ->where('status', SourceRowExclusionStatus::Approved)
            ->when($ignoreExclusionId !== null, fn ($query) => $query->where('id', '<>', $ignoreExclusionId))
            ->sum('excluded_ratio');

        if ($mapped + $excluded + $ratio > 1.00001) {
            throw ValidationException::withMessages(['excluded_ratio' => 'Mapping and exclusion ratios for one source row cannot exceed 1.']);
        }
    }

    private function updateRowResolution(SourceRow $row): void
    {
        $mapped = (float) $row->canonicalFacts()->sum('split_ratio');
        $excluded = (float) $row->exclusions()->where('status', SourceRowExclusionStatus::Approved)->sum('excluded_ratio');
        $total = $mapped + $excluded;
        $status = $total >= 0.99999
            ? ($mapped > 0 && $excluded > 0 ? SourceRowStatus::Resolved : ($excluded > 0 ? SourceRowStatus::Excluded : SourceRowStatus::Mapped))
            : ($total > 0 ? SourceRowStatus::Review : SourceRowStatus::Unmapped);
        $row->update(['status' => $status, 'unmatched_reason' => $status === SourceRowStatus::Unmapped ? $row->unmatched_reason : null]);
    }

    private function approvalService(): ApprovalService
    {
        return app(ApprovalService::class);
    }
}
