<?php

namespace App\Services;

use App\Enums\CanonicalShaFactType;
use App\Enums\SourceMappingRuleStatus;
use App\Enums\SourceRowStatus;
use App\Models\CanonicalShaFact;
use App\Models\SourceDecision;
use App\Models\SourceMappingRule;
use App\Models\SourceRow;
use App\Models\StagedSource;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CrossWalkService
{
    public function createRule(User $reviewer, array $attributes): SourceMappingRule
    {
        Gate::forUser($reviewer)->authorize('create', SourceMappingRule::class);
        $validated = validator($attributes, [
            'source_system' => ['required', 'string', 'max:255'],
            'source_code' => ['nullable', 'string', 'max:255'],
            'source_label' => ['required', 'string', 'max:255'],
            'icha_dimensions' => ['required', 'array', 'min:1'],
            'split_ratio' => ['required', 'numeric', 'gt:0', 'lte:1'],
            'split_basis' => ['nullable', 'string', 'max:2000'],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date', 'after:effective_from'],
        ])->validate();
        if ((float) $validated['split_ratio'] < 1 && ! filled($validated['split_basis'] ?? null)) {
            throw ValidationException::withMessages(['split_basis' => 'A split basis is required for apportioned mappings.']);
        }

        return SourceMappingRule::create([
            ...$validated,
            'rule_id' => (string) Str::uuid(),
            'country_code' => config('health_financing.instance.country_code'),
            'status' => SourceMappingRuleStatus::Draft,
            'version' => 'cross-walk-v1',
            'created_by_user_id' => $reviewer->id,
        ]);
    }

    public function approveRule(SourceMappingRule $rule, User $reviewer): SourceMappingRule
    {
        Gate::forUser($reviewer)->authorize('update', $rule);
        if ($rule->getRawOriginal('status') !== SourceMappingRuleStatus::Draft->value) {
            throw ValidationException::withMessages(['rule' => 'Only draft mapping rules can be approved.']);
        }
        if ($rule->created_by_user_id === $reviewer->id) {
            throw new AuthorizationException('Self-approval of mapping rules is not permitted.');
        }
        $rule->update(['status' => SourceMappingRuleStatus::Approved, 'approved_by_user_id' => $reviewer->id]);

        return $rule->refresh();
    }

    public function retireRule(SourceMappingRule $rule, User $reviewer): SourceMappingRule
    {
        Gate::forUser($reviewer)->authorize('update', $rule);
        $rule->update(['status' => SourceMappingRuleStatus::Retired, 'retired_at' => now()]);

        return $rule->refresh();
    }

    public function createRow(User $reviewer, array $attributes): SourceRow
    {
        Gate::forUser($reviewer)->authorize('create', SourceMappingRule::class);
        $validated = validator($attributes, [
            'staged_source_id' => ['required', 'integer'],
            'source_code' => ['nullable', 'string', 'max:255'],
            'source_label' => ['required', 'string', 'max:255'],
            'value' => ['required', 'numeric'],
            'unit' => ['required', 'string', 'max:100'],
            'period' => ['required', 'string', 'max:50'],
            'geography' => ['required', 'string', 'max:100'],
            'grain' => ['required', 'string', 'max:100'],
        ])->validate();
        $source = StagedSource::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($validated['staged_source_id']);

        return SourceRow::create([
            ...$validated,
            'source_row_id' => (string) Str::uuid(),
            'country_code' => $source->country_code,
            'status' => SourceRowStatus::Unmapped,
            'created_by_user_id' => $reviewer->id,
        ]);
    }

    public function mapRow(SourceRow $row, SourceMappingRule $rule, User $reviewer): ?CanonicalShaFact
    {
        Gate::forUser($reviewer)->authorize('update', $rule);
        if ($rule->getRawOriginal('status') !== SourceMappingRuleStatus::Approved->value) {
            throw ValidationException::withMessages(['mapping' => 'Only unmapped rows and approved rules can be processed.']);
        }
        $source = StagedSource::query()->with('submission')->findOrFail($row->staged_source_id);
        if ($row->country_code !== config('health_financing.instance.country_code') || $source->country_code !== $row->country_code || $rule->country_code !== $row->country_code) {
            throw new AuthorizationException('Cross-walk records must share the Ethiopia country scope.');
        }
        $periodDate = CarbonImmutable::createFromFormat('Y', substr($row->period, 0, 4))->startOfYear();
        if (($rule->effective_from !== null && $periodDate->isBefore($rule->effective_from)) || ($rule->effective_until !== null && $periodDate->isAfter($rule->effective_until))) {
            $row->update(['status' => SourceRowStatus::Review, 'unmatched_reason' => 'The mapping rule is outside its effective period.']);

            return null;
        }
        $payloadManifest = $source->getAttribute('payload_manifest');
        $payloadManifest = is_array($payloadManifest) ? $payloadManifest : [];
        $metadata = is_array($payloadManifest['metadata'] ?? null) ? $payloadManifest['metadata'] : [];
        $sourceSystem = (string) ($metadata['source_system'] ?? '');
        if ($sourceSystem !== $rule->source_system || ($rule->source_code !== null && $row->source_code !== $rule->source_code) || $row->source_label !== $rule->source_label) {
            $row->update(['status' => SourceRowStatus::Review, 'unmatched_reason' => 'No approved rule matches the source system and label.']);

            return null;
        }
        $decision = SourceDecision::query()
            ->approved()
            ->where('selected_staged_source_id', $source->id)
            ->where('concept', $metadata['concepts'][0] ?? '')
            ->where('period', $row->period)
            ->where('geography', $row->geography)
            ->where('grain', $row->grain)
            ->first();
        if ($decision === null) {
            throw ValidationException::withMessages(['source_decision' => 'An approved source decision is required before mapping this row.']);
        }

        $splitRatio = (float) $rule->split_ratio;

        $existingRatio = (float) CanonicalShaFact::query()->where('source_row_id', $row->id)->sum('split_ratio');
        if ($existingRatio + $splitRatio > 1) {
            throw ValidationException::withMessages(['split_ratio' => 'Mapping ratios for one source row cannot exceed 1.']);
        }

        return DB::transaction(function () use ($row, $rule, $source, $decision, $splitRatio, $existingRatio): CanonicalShaFact {
            $fact = CanonicalShaFact::create([
                'fact_id' => (string) Str::uuid(),
                'source_row_id' => $row->id,
                'staged_source_id' => $source->id,
                'mapping_rule_id' => $rule->id,
                'country_code' => $row->country_code,
                'period' => $row->period,
                'geography' => $row->geography,
                'grain' => $row->grain,
                'fact_type' => $splitRatio < 1 ? CanonicalShaFactType::Apportioned : CanonicalShaFactType::Observed,
                'value' => (float) $row->value * $splitRatio,
                'unit' => $row->unit,
                'icha_dimensions' => $rule->icha_dimensions,
                'split_ratio' => $splitRatio,
                'split_basis' => $rule->split_basis,
                'lineage' => [
                    'source_row_id' => $row->source_row_id,
                    'staged_source_id' => $source->staged_source_id,
                    'source_checksum' => $source->checksum,
                    'mapping_rule_id' => $rule->rule_id,
                    'mapping_rule_version' => $rule->version,
                    'source_decision_id' => $decision->decision_id,
                    'split_ratio' => $splitRatio,
                ],
            ]);
            $row->update(['status' => $existingRatio + $splitRatio >= 1 ? SourceRowStatus::Mapped : SourceRowStatus::Review, 'mapping_rule_id' => $rule->id, 'unmatched_reason' => null]);

            return $fact;
        });
    }
}
