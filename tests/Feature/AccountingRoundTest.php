<?php

use App\Models\AccountingRound;
use App\Models\CanonicalShaFact;
use App\Models\IchaClassification;
use App\Models\ReportingPeriod;
use App\Models\User;
use App\Services\AccountingRoundService;
use App\Services\ShaAccountService;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function accountingRoundAdmin(): User
{
    return User::factory()->administrator()->create();
}

function accountingPeriod(): ReportingPeriod
{
    return ReportingPeriod::query()->firstOrCreate(
        ['country_code' => config('health_financing.instance.country_code'), 'label' => 'FY 2024/25'],
        [
            'period_id' => (string) str()->uuid(),
            'period_type' => 'fiscal_year',
            'starts_on' => '2024-07-01',
            'ends_on' => '2025-06-30',
            'is_active' => true,
        ],
    );
}

function accountingRoundMetadata(string $name): array
{
    return [
        'name' => $name,
        'description' => 'Accounting exercise description.',
        'purpose' => 'Produce the official national health accounts estimate.',
        'analytical_scope' => 'National current and capital health expenditure.',
        'methodology_version' => 'SHA 2011',
        'reporting_currency' => 'ETB',
        'currency_basis' => 'current_local_currency',
        'exchange_rate_basis' => 'Not applicable for local-currency reporting.',
        'assumptions' => 'Approved source facts represent the selected reporting scope.',
        'limitations' => 'Coverage depends on approved source submissions.',
        'preparation_notes' => 'Prepared for the annual health financing review.',
    ];
}

function activeAccountingRound(User $administrator, string $name): AccountingRound
{
    $service = app(AccountingRoundService::class);
    $round = $service->create($administrator, accountingRoundMetadata($name), [accountingPeriod()->id]);

    return $service->activate($administrator, $round);
}

test('rounds index opens the create form without leaving the active submenu', function () {
    $administrator = accountingRoundAdmin();

    $this->actingAs($administrator)
        ->get('/workspace/statistical-accounts/rounds')
        ->assertSuccessful()
        ->assertSee('Available rounds')
        ->assertSee('Create draft round')
        ->assertDontSee('Round name');

    Livewire::actingAs($administrator)
        ->test('pages::health-accounts.rounds.index')
        ->call('create')
        ->assertSet('roundView', 'create')
        ->assertSee('Create a draft round')
        ->assertSee('lg:grid-cols-2', false)
        ->assertSee('lg:grid-cols-3', false)
        ->assertSee('lg:col-span-2', false)
        ->assertDontSee('Available rounds')
        ->call('index')
        ->assertSet('roundView', 'index')
        ->assertSee('Available rounds');
});

test('round form uses controlled methodology and currency options and cancel returns to the index', function () {
    $administrator = accountingRoundAdmin();
    $period = accountingPeriod();
    $round = app(AccountingRoundService::class)->create($administrator, accountingRoundMetadata('Editable round'), [$period->id]);

    Livewire::actingAs($administrator)
        ->test('pages::health-accounts.rounds.index')
        ->call('editRound', $round->id)
        ->assertSee('SHA 2011')
        ->assertSee('ETB')
        ->assertSee('EUR')
        ->call('cancelEdit')
        ->assertSet('roundView', 'index')
        ->assertSee('Available rounds');
});

test('accounting round metadata rejects unsupported methodology and currency', function () {
    $administrator = accountingRoundAdmin();

    expect(fn () => app(AccountingRoundService::class)->create($administrator, [
        ...accountingRoundMetadata('Invalid metadata'),
        'methodology_version' => 'Unsupported methodology',
    ], [accountingPeriod()->id]))->toThrow(ValidationException::class);

    expect(fn () => app(AccountingRoundService::class)->create($administrator, [
        ...accountingRoundMetadata('Invalid currency'),
        'reporting_currency' => 'GBP',
    ], [accountingPeriod()->id]))->toThrow(ValidationException::class);
});

test('administrators explicitly activate independent rounds for the same period', function () {
    $administrator = accountingRoundAdmin();
    $period = accountingPeriod();
    $service = app(AccountingRoundService::class);

    $official = $service->create($administrator, accountingRoundMetadata('Official estimate'), [$period->id]);
    $research = $service->create($administrator, accountingRoundMetadata('Research scenario'), [$period->id]);

    expect($official->status)->toBe('DRAFT')
        ->and($research->status)->toBe('DRAFT');

    $official = $service->activate($administrator, $official);
    $research = $service->activate($administrator, $research);

    expect($official->status)->toBe('OPEN')
        ->and($research->status)->toBe('OPEN')
        ->and($official->periods)->toHaveCount(1)
        ->and($research->periods)->toHaveCount(1);
});

test('round-selected facts do not cross into another round account', function () {
    $administrator = accountingRoundAdmin();
    $period = accountingPeriod();
    $roundService = app(AccountingRoundService::class);
    $official = activeAccountingRound($administrator, 'Official estimate');
    $research = activeAccountingRound($administrator, 'Research scenario');
    $fact = CanonicalShaFact::factory()->create([
        'period' => 'FY 2024/25',
        'geography' => 'national',
    ]);

    $roundService->selectFact($administrator, $official, $fact);

    $officialAccount = app(ShaAccountService::class)->assemble($administrator, [
        'accounting_round_id' => $official->id,
        'period' => 'FY 2024/25',
        'geography' => 'national',
        'version' => 'sha-account-official-v1',
    ]);

    expect($officialAccount->accounting_round_id)->toBe($official->id)
        ->and($officialAccount->rows)->toHaveCount(1)
        ->and(fn () => app(ShaAccountService::class)->assemble($administrator, [
            'accounting_round_id' => $research->id,
            'period' => 'FY 2024/25',
            'geography' => 'national',
            'version' => 'sha-account-research-v1',
        ]))->toThrow(ValidationException::class);
});

test('account assembly records facts selected in the account form', function () {
    $administrator = accountingRoundAdmin();
    $period = accountingPeriod();
    $round = activeAccountingRound($administrator, 'Form selection round');
    $fact = CanonicalShaFact::factory()->create([
        'period' => 'FY 2024/25',
        'geography' => 'national',
    ]);

    $account = app(ShaAccountService::class)->assemble($administrator, [
        'accounting_round_id' => $round->id,
        'period' => 'FY 2024/25',
        'geography' => 'national',
        'version' => 'sha-account-form-selection-v1',
        'canonical_sha_fact_ids' => [$fact->id],
    ]);

    expect($account->rows)->toHaveCount(1)
        ->and($round->fresh()->inputs)->toHaveCount(1)
        ->and($round->fresh()->inputs->first()->canonical_sha_fact_id)->toBe($fact->id);
});

test('account assembly rejects selected facts outside its scope', function () {
    $administrator = accountingRoundAdmin();
    $period = accountingPeriod();
    $round = activeAccountingRound($administrator, 'Scoped form round');
    $fact = CanonicalShaFact::factory()->create(['period' => 'FY 2023/24', 'geography' => 'national']);

    expect(fn () => app(ShaAccountService::class)->assemble($administrator, [
        'accounting_round_id' => $round->id,
        'period' => 'FY 2024/25',
        'geography' => 'national',
        'version' => 'sha-account-invalid-selection-v1',
        'canonical_sha_fact_ids' => [$fact->id],
    ]))->toThrow(ValidationException::class);
});

test('closed rounds reject further fact selection', function () {
    $administrator = accountingRoundAdmin();
    $period = accountingPeriod();
    $roundService = app(AccountingRoundService::class);
    $round = activeAccountingRound($administrator, 'Closed round');
    $fact = CanonicalShaFact::factory()->create();
    $roundService->close($administrator, $round);

    expect(fn () => $roundService->selectFact($administrator, $round, $fact))
        ->toThrow(ValidationException::class);
});

test('round activation freezes verified classification snapshots', function () {
    $administrator = accountingRoundAdmin();
    $period = accountingPeriod();

    $round = app(AccountingRoundService::class)->create($administrator, accountingRoundMetadata('Metadata round'), [$period->id]);

    expect($round->classification_versions)->toBeNull();

    $round = app(AccountingRoundService::class)->activate($administrator, $round);

    expect($round->purpose)->toBe('Produce the official national health accounts estimate.')
        ->and($round->currency_basis->value)->toBe('current_local_currency')
        ->and($round->classification_versions)->toBe(['HC' => 'SHA-2011', 'HP' => 'SHA-2011', 'HF' => 'SHA-2011']);
});

test('rounds select exactly one verified version for each core classification', function () {
    $administrator = accountingRoundAdmin();
    $alternateHc = IchaClassification::query()->create([
        'dimension' => 'HC', 'version' => 'SHA-2011-NATIONAL', 'title' => 'National health care functions',
        'source_name' => 'National authority', 'source_uri' => 'https://example.test/hc', 'source_published_year' => 2024,
        'verification_status' => 'VERIFIED', 'verified_at' => now(),
        'framework_role' => 'CORE', 'classification_group' => 'CORE', 'sort_order' => 10,
    ]);
    $classificationIds = IchaClassification::query()
        ->whereIn('dimension', ['HP', 'HF'])
        ->where('verification_status', 'VERIFIED')
        ->get()
        ->unique('dimension')
        ->pluck('id')
        ->push($alternateHc->id)
        ->all();

    $round = app(AccountingRoundService::class)->create($administrator, accountingRoundMetadata('Versioned core round'), [accountingPeriod()->id], $classificationIds);
    $round = app(AccountingRoundService::class)->activate($administrator, $round);

    expect($round->classification_versions)->toMatchArray(['HC' => 'SHA-2011-NATIONAL', 'HP' => 'SHA-2011', 'HF' => 'SHA-2011']);
});

test('round metadata can be updated while draft and locks at activation', function () {
    $administrator = accountingRoundAdmin();
    $period = accountingPeriod();
    $service = app(AccountingRoundService::class);
    $round = $service->create($administrator, accountingRoundMetadata('Editable round'), [$period->id]);

    $updated = $service->updateMetadata($administrator, $round, accountingRoundMetadata('Updated round'));

    expect($updated->name)->toBe('Updated round')
        ->and($updated->metadataIsEditable())->toBeTrue()
        ->and($updated->classification_versions)->toBeNull();

    $service->activate($administrator, $updated);

    expect($updated->refresh()->metadataIsEditable())->toBeFalse()
        ->and(fn () => $service->updateMetadata($administrator, $updated, accountingRoundMetadata('Locked update')))
        ->toThrow(ValidationException::class)
        ->and(fn () => $updated->update(['purpose' => 'Changed outside the governed service.']))
        ->toThrow(LogicException::class, 'Accounting round metadata is immutable after activation.')
        ->and(fn () => $updated->classifications()->detach($updated->classifications()->firstOrFail()->id))
        ->toThrow(LogicException::class, 'Accounting round classifications are immutable after activation.')
        ->and(fn () => $updated->periods()->detach($updated->periods()->firstOrFail()->id))
        ->toThrow(LogicException::class, 'Accounting round reporting periods are immutable after activation.')
        ->and(fn () => $updated->classifications()->firstOrFail()->accountingRounds()->detach($updated->id))
        ->toThrow(LogicException::class, 'Accounting round classifications are immutable after activation.')
        ->and(fn () => $updated->periods()->firstOrFail()->rounds()->detach($updated->id))
        ->toThrow(LogicException::class, 'Accounting round reporting periods are immutable after activation.');
});
