<?php

use App\Enums\DerivedIndicatorQualityStatus;
use App\Enums\IndicatorContractStatus;
use App\Enums\ReferenceInputStatus;
use App\Enums\ShaAccountStatus;
use App\Enums\ShaCoverageStatus;
use App\Enums\ShaValueType;
use App\Models\AccountingRound;
use App\Models\DerivedIndicator;
use App\Models\IndicatorContract;
use App\Models\IndicatorContractDependency;
use App\Models\ReferenceInput;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\User;
use App\Services\DerivedIndicatorService;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function derivedContract(): IndicatorContract
{
    return IndicatorContract::factory()->create([
        'code' => 'CHE_GDP',
        'status' => IndicatorContractStatus::Approved,
        'unit' => 'PERCENT',
        'quality_rules' => ['display_precision' => 2],
    ]);
}

function derivedRound(User $analyst): AccountingRound
{
    return testActiveAccountingRound($analyst, 'Derived indicator test round');
}

function derivedRoundForAccount(User $analyst, ShaAccount $account): AccountingRound
{
    $round = derivedRound($analyst);
    $account->update(['accounting_round_id' => $round->id]);

    return $round;
}

function derivedAccount(float $value, array $attributes = [], array $rowAttributes = []): ShaAccount
{
    $account = ShaAccount::factory()->create(['status' => ShaAccountStatus::Approved, 'period' => '2024', 'geography' => 'national', ...$attributes]);
    ShaAccountRow::factory()->create(['sha_account_id' => $account->id, 'canonical_sha_fact_id' => null, 'value' => $value, 'unit' => 'ETB', 'value_type' => ShaValueType::Reported, 'coverage_status' => ShaCoverageStatus::Complete, ...$rowAttributes]);

    return $account;
}

function derivedReference(float $value, array $attributes = []): ReferenceInput
{
    return ReferenceInput::factory()->create(['status' => ReferenceInputStatus::Approved, 'period' => '2024', 'value' => $value, 'unit' => 'ETB', ...$attributes]);
}

function attachDerivedDependencies(IndicatorContract $contract, ShaAccount $account, ReferenceInput $reference): void
{
    IndicatorContractDependency::create(['indicator_contract_id' => $contract->id, 'sha_account_id' => $account->id, 'dependency_type' => 'sha_account', 'dependency_role' => 'numerator', 'version_snapshot' => $account->version, 'required' => true, 'lineage' => ['pinned' => true]]);
    IndicatorContractDependency::create(['indicator_contract_id' => $contract->id, 'reference_input_id' => $reference->id, 'dependency_type' => 'reference_input', 'dependency_role' => 'denominator', 'version_snapshot' => $reference->version, 'required' => true, 'lineage' => ['pinned' => true]]);
}

test('an approved contract calculates a precise immutable derived indicator', function () {
    $analyst = User::factory()->administrator()->create();
    $contract = derivedContract();
    $account = derivedAccount(100);
    $reference = derivedReference(3);
    attachDerivedDependencies($contract, $account, $reference);

    $round = derivedRoundForAccount($analyst, $account);
    $result = app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', 'national', $round);

    expect($result->value)->toBe('3333.333333333300')
        ->and($result->display_value)->toBe('3333.330000')
        ->and($result->display_precision)->toBe(2)
        ->and($result->contract_version)->toBe($contract->version)
        ->and($result->dependency_manifest)->toHaveCount(2)
        ->and(fn () => $result->update(['value' => 1]))->toThrow(LogicException::class)
        ->and(fn () => $result->delete())->toThrow(LogicException::class);

    $recalculated = app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', 'national', $round);

    expect($recalculated->result_version)->toBe('derived-v1')
        ->and(DerivedIndicator::query()->where('indicator_contract_id', $contract->id)->count())->toBe(1);
});

test('derived results inherit partial and non-reported dependency quality', function () {
    $analyst = User::factory()->administrator()->create();
    $contract = derivedContract();
    $account = derivedAccount(250, ['is_partial' => true, 'partial_scope' => ['geography' => 'national'], 'limitations' => ['impact' => 'Coverage gap']], ['value_type' => ShaValueType::Estimated]);
    $reference = derivedReference(1000, ['data_type' => 'ESTIMATED']);
    attachDerivedDependencies($contract, $account, $reference);

    $result = app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', 'national', derivedRoundForAccount($analyst, $account));

    expect($result->quality_status)->toBe(DerivedIndicatorQualityStatus::Partial)
        ->and($result->data_type)->toBe('ESTIMATED')
        ->and($result->limitations)->toHaveKeys(['inherited_quality', 'sha_account_partial_scope', 'sha_account_limitations']);
});

test('critical or unapproved dependencies block calculation', function () {
    $analyst = User::factory()->administrator()->create();
    $contract = derivedContract();
    $account = derivedAccount(100);
    $reference = derivedReference(1000, ['status' => ReferenceInputStatus::Draft]);
    attachDerivedDependencies($contract, $account, $reference);

    $round = derivedRoundForAccount($analyst, $account);
    expect(fn () => app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', 'national', $round))
        ->toThrow(ValidationException::class);

    $reference->update(['status' => ReferenceInputStatus::Approved]);
    $account->qualityFindings()->create(['code' => 'reconciliation_failed', 'severity' => 'CRITICAL', 'message' => 'Failed reconciliation.', 'scope' => [], 'details' => [], 'resolved' => false]);

    expect(fn () => app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', 'national', $round))
        ->toThrow(ValidationException::class);
});

test('indicator calculation requires an open round declaring the period', function () {
    $analyst = User::factory()->administrator()->create();
    $contract = derivedContract();
    $account = derivedAccount(100);
    $reference = derivedReference(3);
    attachDerivedDependencies($contract, $account, $reference);
    $round = derivedRound($analyst);
    $round->update(['status' => 'CLOSED', 'closed_at' => now()]);

    expect(fn () => app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', 'national', $round))
        ->toThrow(ValidationException::class, 'The selected accounting round must be open and declare the indicator period.');
});

test('indicator calculation rejects account evidence from another round', function () {
    $analyst = User::factory()->administrator()->create();
    $contract = derivedContract();
    $account = derivedAccount(100);
    $reference = derivedReference(3);
    attachDerivedDependencies($contract, $account, $reference);
    $selectedRound = derivedRound($analyst);
    $otherRound = testActiveAccountingRound($analyst, 'Other derived indicator round');
    $account->update(['accounting_round_id' => $otherRound->id]);

    expect(fn () => app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', 'national', $selectedRound))
        ->toThrow(ValidationException::class, 'Every SHA account dependency must belong to the selected round');
});

test('preparedness spending requires an explicit evidence dependency', function () {
    $analyst = User::factory()->administrator()->create();
    $contract = IndicatorContract::factory()->create(['code' => 'PREPAREDNESS_SPENDING', 'status' => IndicatorContractStatus::Approved, 'quality_rules' => ['evidence_gated' => true]]);
    $account = derivedAccount(250);
    $reference = derivedReference(1);
    IndicatorContractDependency::create(['indicator_contract_id' => $contract->id, 'sha_account_id' => $account->id, 'dependency_type' => 'sha_account', 'dependency_role' => 'numerator', 'version_snapshot' => $account->version, 'required' => true, 'lineage' => ['pinned' => true]]);
    IndicatorContractDependency::create(['indicator_contract_id' => $contract->id, 'reference_input_id' => $reference->id, 'dependency_type' => 'reference_input', 'dependency_role' => 'quality', 'version_snapshot' => $reference->version, 'required' => true, 'lineage' => ['pinned' => true]]);

    $result = app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', 'national', derivedRoundForAccount($analyst, $account));

    expect($result->value)->toBe('250.000000000000');
});

test('period, geography, and country scope are enforced for dependencies', function () {
    $analyst = User::factory()->administrator()->create();
    $contract = derivedContract();
    $account = derivedAccount(100, ['geography' => 'regional']);
    $reference = derivedReference(1000);
    attachDerivedDependencies($contract, $account, $reference);

    expect(fn () => app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', 'national', derivedRoundForAccount($analyst, $account)))
        ->toThrow(ValidationException::class);
});

test('derived results are visible in the country-scoped analytics workspace', function () {
    $user = User::factory()->administrator()->create();
    $round = derivedRound($user);

    $this->actingAs($user)->withSession(['health_financing.accounting_round_id' => $round->id])->get('/workspace/indicators/derived-results')
        ->assertSuccessful()
        ->assertSee('Indicators');

    $this->actingAs(User::factory()->create(['country_code' => 'UGA']))
        ->get('/workspace/indicators/derived-results')
        ->assertForbidden();
});

test('currency-valued derived results use the configured currency precision', function () {
    $user = User::factory()->administrator()->create();
    $round = derivedRound($user);
    config(['health_financing.display.currency_decimal_places' => 3]);
    DerivedIndicator::factory()->create(['unit' => 'CURRENCY', 'display_value' => 1234.5]);

    $this->actingAs($user)
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get('/workspace/indicators/derived-results')
        ->assertSuccessful()
        ->assertSee('1,234.500 CURRENCY')
        ->assertSee('250.000 ETB / 1,000.000 ETB');
});

test('calculation workspace marks an existing result instead of offering a duplicate calculation', function () {
    $analyst = User::factory()->administrator()->create();
    $contract = derivedContract();
    $account = derivedAccount(100);
    $reference = derivedReference(3);
    attachDerivedDependencies($contract, $account, $reference);
    app(DerivedIndicatorService::class)->calculate($analyst, $contract, '2024', 'national', derivedRoundForAccount($analyst, $account));

    Livewire::actingAs($analyst)
        ->test('pages::analytics.indicators.contracts.index')
        ->set('view', 'derived-results')
        ->assertSee('Already calculated')
        ->assertSee('derived-v1');
});
