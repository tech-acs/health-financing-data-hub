<?php

namespace App\Services;

use App\Enums\DisclosureClearanceDecision;
use App\Models\DerivedIndicator;
use App\Models\DisclosureClearance;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DisclosureClearanceService
{
    private const ASSESSMENTS = ['re_identification', 'small_cell', 'geography', 'uniqueness', 'sensitive_group', 'differencing', 'package_combination', 'audience', 'source_terms'];

    /** @param array<string, mixed> $attributes */
    public function create(User $reviewer, array $attributes): DisclosureClearance
    {
        Gate::forUser($reviewer)->authorize('create', DisclosureClearance::class);
        $validated = validator($attributes, [
            'artifact_type' => ['required', 'string', 'max:50'], 'artifact_id' => ['required', 'integer'],
            'output_type' => ['required', 'string', 'max:50'], 'output_id' => ['required', 'integer'],
            'audience' => ['required', 'string', Rule::in(['private', 'public'])], 'assessment' => ['required', 'array'],
            'assessment.*' => ['required', 'string', 'in:LOW,MEDIUM,HIGH'], 'source_terms' => ['required', 'array'],
            'manifest_linkage' => ['required', 'array', 'min:1'], 'statistical_release_package_id' => ['nullable', 'integer', 'exists:statistical_release_packages,id'],
        ])->validate();
        foreach (self::ASSESSMENTS as $assessment) {
            if (! isset($validated['assessment'][$assessment])) {
                throw ValidationException::withMessages(['assessment' => 'Every disclosure risk dimension must be assessed.']);
            }
        }
        $indicator = $validated['output_type'] === 'derived_indicator' ? DerivedIndicator::query()->whereKey($validated['output_id'])->where('country_code', config('health_financing.instance.country_code'))->first() : null;
        if ($indicator === null || ! $indicator->is_restricted || ($indicator->restricted_artifact_type === null && $indicator->restricted_artifact_id === null && $validated['artifact_type'] !== 'derived_indicator')) {
            throw ValidationException::withMessages(['output_id' => 'Disclosure clearance is only required for a restricted Ethiopia-derived output.']);
        }

        return DisclosureClearance::create([...$validated, 'clearance_id' => (string) Str::uuid(), 'country_code' => config('health_financing.instance.country_code'), 'decision' => DisclosureClearanceDecision::Pending, 'reviewer_user_id' => $reviewer->id]);
    }

    public function decide(DisclosureClearance $clearance, User $reviewer, DisclosureClearanceDecision $decision, ?array $transformation = null, ?array $limitations = null, ?string $reReviewAt = null): DisclosureClearance
    {
        Gate::forUser($reviewer)->authorize('update', $clearance);
        validator(['re_review_at' => $reReviewAt], ['re_review_at' => ['nullable', 'date']])->validate();
        if ($clearance->getRawOriginal('decision') !== DisclosureClearanceDecision::Pending->value) {
            throw ValidationException::withMessages(['clearance' => 'Only pending disclosure clearances can be decided.']);
        }
        $sourceTerms = $clearance->getAttribute('source_terms');
        $sourceTerms = is_array($sourceTerms) ? $sourceTerms : [];
        $assessment = $clearance->getAttribute('assessment');
        $assessment = is_array($assessment) ? $assessment : [];
        if ($decision === DisclosureClearanceDecision::Cleared && ($sourceTerms['publication_allowed'] ?? false) !== true) {
            throw ValidationException::withMessages(['decision' => 'Source terms override statistical risk and do not permit clearance.']);
        }
        if ($decision === DisclosureClearanceDecision::Cleared && $clearance->audience === 'public' && collect($assessment)->contains(fn (string $level): bool => $level !== 'LOW')) {
            throw ValidationException::withMessages(['assessment' => 'Public clearance requires low risk across every disclosure dimension.']);
        }
        if (in_array($decision, [DisclosureClearanceDecision::Suppressed, DisclosureClearanceDecision::Generalized], true) && ($transformation === null || $limitations === null)) {
            throw ValidationException::withMessages(['transformation' => 'Suppression or generalization requires a transformation and scoped limitation.']);
        }

        $clearance->update(['decision' => $decision, 'transformation' => $transformation, 'limitations' => $limitations, 'reviewer_user_id' => $reviewer->id, 'reviewed_at' => now(), 're_review_at' => $reReviewAt]);

        return $clearance->refresh();
    }
}
