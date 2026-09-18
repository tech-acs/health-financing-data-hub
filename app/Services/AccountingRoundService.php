<?php

namespace App\Services;

use App\Enums\CurrencyBasis;
use App\Models\AccountingRound;
use App\Models\AccountingRoundInput;
use App\Models\CanonicalShaFact;
use App\Models\IchaClassification;
use App\Models\ReportingPeriod;
use App\Models\SourceDecision;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AccountingRoundService
{
    /**
     * @param  array<int, int>  $reportingPeriodIds
     * @param  array<int, int>|null  $classificationIds
     * @param  array<int|string, int|string|null>  $maximumLevels
     */
    public function create(User $administrator, array $attributes, array $reportingPeriodIds, ?array $classificationIds = null, array $maximumLevels = []): AccountingRound
    {
        $this->authorizeAdministrator($administrator);
        $validated = $this->validatedMetadata($attributes);
        $periods = ReportingPeriod::query()
            ->where('is_active', true)
            ->whereIn('id', $reportingPeriodIds)
            ->get();
        if ($periods->count() !== count(array_unique($reportingPeriodIds))) {
            throw ValidationException::withMessages(['reportingPeriodIds' => 'Every reporting period must belong to this deployment.']);
        }

        $classifications = $this->selectedClassifications($classificationIds);
        $classificationScope = $this->classificationScope($classifications, $maximumLevels);

        return DB::transaction(function () use ($administrator, $validated, $periods, $classificationScope): AccountingRound {
            $round = AccountingRound::create([
                'round_id' => (string) Str::uuid(),
                'country_code' => config('health_financing.instance.country_code'),
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                ...$this->metadataAttributes($validated),
                'status' => 'DRAFT',
                'created_by_user_id' => $administrator->id,
            ]);
            $round->periods()->sync($periods->modelKeys());
            $round->classifications()->sync($classificationScope);

            return $round->load(['periods', 'classifications']);
        });
    }

    /**
     * @param  array<int, int>|null  $reportingPeriodIds
     * @param  array<int, int>|null  $classificationIds
     * @param  array<int|string, int|string|null>  $maximumLevels
     */
    public function updateMetadata(User $administrator, AccountingRound $round, array $attributes, ?array $reportingPeriodIds = null, ?array $classificationIds = null, array $maximumLevels = []): AccountingRound
    {
        $this->authorizeAdministrator($administrator);
        if (! $round->metadataIsEditable()) {
            throw ValidationException::withMessages(['round' => 'Metadata cannot be changed after the round is closed or an account has been assembled.']);
        }

        $validated = $this->validatedMetadata($attributes);

        DB::transaction(function () use ($round, $validated, $reportingPeriodIds, $classificationIds, $maximumLevels): void {
            $round->update([
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                ...$this->metadataAttributes($validated),
            ]);
            if ($reportingPeriodIds !== null) {
                $periods = ReportingPeriod::query()->where('is_active', true)->whereIn('id', $reportingPeriodIds)->get();
                if ($periods->count() !== count(array_unique($reportingPeriodIds))) {
                    throw ValidationException::withMessages(['reportingPeriodIds' => 'Every reporting period must belong to this deployment.']);
                }
                $round->periods()->sync($periods->modelKeys());
            }
            if ($classificationIds !== null) {
                $classifications = $this->selectedClassifications($classificationIds);
                $round->classifications()->sync($this->classificationScope($classifications, $maximumLevels));
            }
        });

        return $round->refresh()->load(['periods', 'classifications']);
    }

    public function close(User $administrator, AccountingRound $round): AccountingRound
    {
        $this->authorizeAdministrator($administrator);
        if ($round->getRawOriginal('status') !== 'OPEN') {
            throw ValidationException::withMessages(['round' => 'Only open accounting rounds can be closed.']);
        }
        $round->update(['status' => 'CLOSED', 'closed_at' => now()]);

        return $round->refresh();
    }

    public function activate(User $administrator, AccountingRound $round): AccountingRound
    {
        $this->authorizeAdministrator($administrator);
        if ($round->getRawOriginal('status') !== 'DRAFT') {
            throw ValidationException::withMessages(['round' => 'Only draft accounting rounds can be activated.']);
        }

        $round->loadMissing(['periods', 'classifications']);
        if ($round->periods->isEmpty()) {
            throw ValidationException::withMessages(['reportingPeriodIds' => 'At least one reporting period is required before activation.']);
        }

        $dimensions = $round->classifications->pluck('dimension');
        $missingCore = collect(['HC', 'HP', 'HF'])->diff($dimensions);
        if ($missingCore->isNotEmpty()) {
            throw ValidationException::withMessages(['classificationIds' => 'The core classifications HC, HP, and HF are required before activation.']);
        }
        if ($round->classifications->contains(fn (IchaClassification $classification): bool => ! $classification->isVerified())) {
            throw ValidationException::withMessages(['classificationIds' => 'Every selected classification must be verified before activation.']);
        }

        $versions = $round->classifications
            ->sortBy('sort_order')
            ->mapWithKeys(fn (IchaClassification $classification): array => [$classification->dimension => $classification->version])
            ->all();

        $round->update([
            'classification_versions' => $versions,
            'status' => 'OPEN',
            'opened_at' => now(),
        ]);

        return $round->refresh()->load(['periods', 'classifications']);
    }

    public function selectFact(User $analyst, AccountingRound $round, CanonicalShaFact $fact): AccountingRoundInput
    {
        if ($round->getRawOriginal('status') !== 'OPEN') {
            throw ValidationException::withMessages(['round' => 'Only open accounting rounds can be changed.']);
        }
        if ($fact->country_code !== $round->country_code) {
            throw ValidationException::withMessages(['fact' => 'The canonical fact is outside the accounting round country.']);
        }
        if (! $round->periods()->where('label', $fact->period)->exists()) {
            throw ValidationException::withMessages(['fact' => 'The canonical fact period is not declared by this accounting round.']);
        }
        if ($analyst->country_code !== $round->country_code) {
            throw ValidationException::withMessages(['fact' => 'The analyst is outside the accounting round country.']);
        }

        $decisionId = data_get($fact->getAttribute('lineage'), 'source_decision_id');
        $sourceDecision = is_string($decisionId) && $decisionId !== ''
            ? SourceDecision::query()->where('decision_id', $decisionId)->where('accounting_round_id', $round->id)->where('status', 'APPROVED')->first()
            : null;
        if (is_string($decisionId) && $decisionId !== '' && $sourceDecision === null) {
            throw ValidationException::withMessages(['fact' => 'The fact source decision must belong to this accounting round.']);
        }

        return AccountingRoundInput::firstOrCreate([
            'accounting_round_id' => $round->id,
            'canonical_sha_fact_id' => $fact->id,
        ], [
            'source_decision_id' => $sourceDecision?->id,
            'selected_by_user_id' => $analyst->id,
        ]);
    }

    public function removeFact(User $analyst, AccountingRound $round, CanonicalShaFact $fact): void
    {
        if ($round->getRawOriginal('status') !== 'OPEN') {
            throw ValidationException::withMessages(['round' => 'Only open accounting rounds can be changed.']);
        }
        $round->inputs()->where('canonical_sha_fact_id', $fact->id)->delete();
    }

    private function authorizeAdministrator(User $administrator): void
    {
        if (! $administrator->hasRole('administrator') || ! $administrator->hasPermissionTo('manage:accounting-rounds')) {
            abort(403);
        }
    }

    /** @return array<string, mixed> */
    private function validatedMetadata(array $attributes): array
    {
        $attributes['reporting_currency'] = strtoupper((string) ($attributes['reporting_currency'] ?? ''));

        return validator($attributes, [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'purpose' => ['required', 'string', 'max:5000'],
            'analytical_scope' => ['required', 'string', 'max:5000'],
            'methodology_version' => ['required', Rule::in(config('health_financing.accounting_round.methodology_versions', []))],
            'reporting_currency' => ['required', Rule::in(config('health_financing.accounting_round.currencies', []))],
            'currency_basis' => ['required', Rule::enum(CurrencyBasis::class)],
            'exchange_rate_basis' => ['nullable', 'string', 'max:5000'],
            'assumptions' => ['nullable', 'string', 'max:5000'],
            'limitations' => ['nullable', 'string', 'max:5000'],
            'preparation_notes' => ['nullable', 'string', 'max:5000'],
        ])->validate();
    }

    /** @return array<string, mixed> */
    private function metadataAttributes(array $validated): array
    {
        $metadata = [
            'purpose' => $validated['purpose'],
            'analytical_scope' => $validated['analytical_scope'],
            'methodology_version' => $validated['methodology_version'],
            'reporting_currency' => $validated['reporting_currency'],
            'currency_basis' => $validated['currency_basis'],
            'exchange_rate_basis' => $validated['exchange_rate_basis'] ?? null,
            'assumptions' => $validated['assumptions'] ?? null,
            'limitations' => $validated['limitations'] ?? null,
            'preparation_notes' => $validated['preparation_notes'] ?? null,
        ];

        return $metadata;
    }

    /** @param array<int, int>|null $classificationIds */
    private function selectedClassifications(?array $classificationIds): Collection
    {
        $query = IchaClassification::query()->where('verification_status', 'VERIFIED');
        $selectedIds = $classificationIds === null
            ? (clone $query)->whereIn('dimension', ['HC', 'HP', 'HF'])->orderBy('sort_order')->get()->unique('dimension')->pluck('id')
            : collect($classificationIds)->map(fn (mixed $id): int => (int) $id)->unique()->values();
        $classifications = (clone $query)->whereIn('id', $selectedIds)->get();

        if ($classifications->count() !== $selectedIds->count()) {
            throw ValidationException::withMessages(['classificationIds' => 'Every selected classification must be a verified classification.']);
        }
        if ($classifications->groupBy('dimension')->contains(fn ($versions): bool => $versions->count() > 1)) {
            throw ValidationException::withMessages(['classificationIds' => 'Select only one version for each classification dimension.']);
        }
        $missingCore = collect(['HC', 'HP', 'HF'])->diff($classifications->pluck('dimension'));
        if ($missingCore->isNotEmpty()) {
            throw ValidationException::withMessages(['classificationIds' => 'Select one verified version for each core classification: HC, HP, and HF.']);
        }

        return $classifications;
    }

    /**
     * @param  Collection<int, IchaClassification>  $classifications
     * @param  array<int|string, int|string|null>  $maximumLevels
     * @return array<int, array{maximum_level: ?int}>
     */
    private function classificationScope(Collection $classifications, array $maximumLevels): array
    {
        $unknownIds = array_diff(array_map('intval', array_keys($maximumLevels)), $classifications->modelKeys());
        if ($unknownIds !== []) {
            throw ValidationException::withMessages(['maximumLevels' => 'Depth can only be configured for selected classifications.']);
        }

        return $classifications->mapWithKeys(function (IchaClassification $classification) use ($maximumLevels): array {
            $maximumLevel = $maximumLevels[$classification->id] ?? null;
            if ($maximumLevel === '' || $maximumLevel === null) {
                return [$classification->id => ['maximum_level' => null]];
            }
            if (filter_var($maximumLevel, FILTER_VALIDATE_INT) === false || (int) $maximumLevel < 1 || (int) $maximumLevel > (int) $classification->codes()->max('level')) {
                throw ValidationException::withMessages(['maximumLevels.'.$classification->id => "Depth must be between 1 and the deepest level in {$classification->dimension}."]);
            }

            return [$classification->id => ['maximum_level' => (int) $maximumLevel]];
        })->all();
    }
}
