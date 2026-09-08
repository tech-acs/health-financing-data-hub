<?php

namespace App\Services;

use App\Enums\CurrencyBasis;
use App\Models\AccountingRound;
use App\Models\AccountingRoundInput;
use App\Models\CanonicalShaFact;
use App\Models\IchaClassification;
use App\Models\ReportingPeriod;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AccountingRoundService
{
    /** @param array<int, int> $reportingPeriodIds */
    public function create(User $administrator, array $attributes, array $reportingPeriodIds): AccountingRound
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

        return DB::transaction(function () use ($administrator, $validated, $periods): AccountingRound {
            $round = AccountingRound::create([
                'round_id' => (string) Str::uuid(),
                'country_code' => config('health_financing.instance.country_code'),
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                ...$this->metadataAttributes($validated),
                'status' => 'OPEN',
                'created_by_user_id' => $administrator->id,
                'opened_at' => now(),
            ]);
            $round->periods()->sync($periods->modelKeys());

            return $round->load('periods');
        });
    }

    public function updateMetadata(User $administrator, AccountingRound $round, array $attributes): AccountingRound
    {
        $this->authorizeAdministrator($administrator);
        if (! $round->metadataIsEditable()) {
            throw ValidationException::withMessages(['round' => 'Metadata cannot be changed after the round is closed or an account has been assembled.']);
        }

        $validated = $this->validatedMetadata($attributes);
        $round->update([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            ...$this->metadataAttributes($validated, false),
        ]);

        return $round->refresh();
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

        return AccountingRoundInput::firstOrCreate([
            'accounting_round_id' => $round->id,
            'canonical_sha_fact_id' => $fact->id,
        ], [
            'source_decision_id' => is_numeric(data_get($fact->getAttribute('lineage'), 'source_decision_id')) ? (int) data_get($fact->getAttribute('lineage'), 'source_decision_id') : null,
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
    private function metadataAttributes(array $validated, bool $captureClassifications = true): array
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

        if ($captureClassifications) {
            $metadata['classification_versions'] = IchaClassification::query()
                ->where('verification_status', 'VERIFIED')
                ->pluck('version', 'dimension')
                ->all();
        }

        return $metadata;
    }
}
