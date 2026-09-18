<?php

namespace App\Services;

use App\Enums\DisclosureClearanceDecision;
use App\Enums\ShaAccountStatus;
use App\Enums\StatisticalReleasePackageStatus;
use App\Models\DerivedIndicator;
use App\Models\DisclosureClearance;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DisclosureClearanceService
{
    private const ASSESSMENTS = ['re_identification', 'small_cell', 'geography', 'uniqueness', 'sensitive_group', 'differencing', 'package_combination', 'audience', 'source_terms'];

    public function reviewableOutputs(): Collection
    {
        $shaAccounts = ReleasePackageItem::query()
            ->with(['package', 'shaAccount'])
            ->where('output_type', 'sha_account')
            ->whereNotNull('sha_account_id')
            ->whereHas('package', function ($query): void {
                $query->where('country_code', config('health_financing.instance.country_code'))
                    ->where('status', StatisticalReleasePackageStatus::Approved)
                    ->where('is_current', true);
            })
            ->whereHas('shaAccount', fn ($query) => $query
                ->where('country_code', config('health_financing.instance.country_code'))
                ->where('status', ShaAccountStatus::Approved))
            ->get()
            ->flatMap(function (ReleasePackageItem $item): array {
                $account = $item->shaAccount;
                if (! $account instanceof ShaAccount) {
                    return [];
                }

                return [[
                    'output_type' => 'sha_account',
                    'output_id' => $account->id,
                    'artifact_type' => 'sha_account',
                    'artifact_id' => $account->id,
                    'code' => (string) $account->getAttribute('account_id'),
                    'version' => (string) $account->getAttribute('version'),
                    'period' => (string) $account->getAttribute('period'),
                    'geography' => (string) $account->getAttribute('geography'),
                    'package_id' => $item->statistical_release_package_id,
                    'package_version' => $item->package instanceof StatisticalReleasePackage ? (string) $item->package->getAttribute('version') : null,
                ]];
            });

        $indicators = DerivedIndicator::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('is_restricted', true)
            ->latest()
            ->limit(100)
            ->get()
            ->map(fn (DerivedIndicator $indicator): array => [
                'output_type' => 'derived_indicator',
                'output_id' => $indicator->id,
                'artifact_type' => $indicator->restricted_artifact_type ?? 'derived_indicator',
                'artifact_id' => $indicator->restricted_artifact_id ?? $indicator->id,
                'code' => $indicator->code,
                'version' => $indicator->result_version,
                'period' => $indicator->period,
                'geography' => $indicator->geography,
                'package_id' => null,
                'package_version' => null,
            ]);

        return collect($shaAccounts->all())->concat($indicators)->values();
    }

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
        if ($validated['output_type'] === 'sha_account') {
            $packageId = $validated['statistical_release_package_id'] ?? null;
            $validAccount = $packageId !== null && ReleasePackageItem::query()
                ->where('statistical_release_package_id', $packageId)
                ->where('output_type', 'sha_account')
                ->where('sha_account_id', $validated['output_id'])
                ->whereHas('package', fn ($query) => $query
                    ->where('country_code', config('health_financing.instance.country_code'))
                    ->where('status', StatisticalReleasePackageStatus::Approved)
                    ->where('is_current', true))
                ->whereHas('shaAccount', fn ($query) => $query
                    ->where('country_code', config('health_financing.instance.country_code'))
                    ->where('status', ShaAccountStatus::Approved))
                ->exists();

            if (! $validAccount || $validated['artifact_type'] !== 'sha_account' || $validated['artifact_id'] !== $validated['output_id']) {
                throw ValidationException::withMessages(['output_id' => 'The SHA account must be included in an approved current release package.']);
            }
        } else {
            $indicator = DerivedIndicator::query()->whereKey($validated['output_id'])->where('country_code', config('health_financing.instance.country_code'))->first();
            if ($indicator === null || ! $indicator->is_restricted || ($indicator->restricted_artifact_type === null && $indicator->restricted_artifact_id === null && $validated['artifact_type'] !== 'derived_indicator')) {
                throw ValidationException::withMessages(['output_id' => 'Disclosure clearance is only available for a restricted derived output or a released SHA account.']);
            }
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
