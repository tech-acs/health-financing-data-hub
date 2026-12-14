<?php

use App\Models\ExchangeDataset;
use App\Models\ExchangeDatasetEdition;
use App\Models\IchaClassification;
use App\Models\ReportingPeriod;
use App\Models\SourceAuthorizationGrant;
use App\Models\User;
use App\Services\AccountingRoundService;
use App\Services\NationalReportRenderer;
use App\Services\ShaAccountService;
use Database\Seeders\IchaCodeListSeeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

function nhaJourney(User $actor, array $rows, bool $restricted = false): array
{
    $period = ReportingPeriod::query()->firstOrCreate(
        ['country_code' => $actor->country_code, 'label' => '2024'],
        ['period_id' => (string) str()->uuid(), 'period_type' => 'calendar_year', 'starts_on' => '2024-01-01', 'ends_on' => '2024-12-31', 'is_active' => true],
    );
    $rounds = app(AccountingRoundService::class);
    $round = $rounds->create($actor, [
        'name' => 'NHA 2024', 'purpose' => 'Working account', 'analytical_scope' => 'National expenditure',
        'methodology_version' => 'SHA 2011', 'reporting_currency' => 'ETB', 'currency_basis' => 'current_local_currency',
    ], [$period->id], IchaClassification::query()->where('verification_status', 'VERIFIED')->orderBy('sort_order')->get()->unique('dimension')->pluck('id')->all(), []);
    $round = $rounds->activate($actor, $round);
    $grant = null;
    if ($restricted) {
        $grant = SourceAuthorizationGrant::factory()->create([
            'status' => 'ACTIVE', 'concepts' => ['health_expenditure'], 'periods' => ['2024'], 'geographies' => ['national'],
            'operations' => ['access', 'transformation', 'reuse', 'export'],
        ]);
        $grant->authorizedUsers()->attach($actor->id);
    }
    $conditions = $grant === null ? [] : [['grant_id' => $grant->id, 'scope' => ['concept' => 'health_expenditure', 'period' => '2024', 'geography' => 'national']]];
    $fields = array_map(fn (array $field): array => $field['name'] === 'value' ? [...$field, 'currency' => 'ETB'] : $field, app(ShaAccountService::class)->exchangeRequirements());
    $dataset = ExchangeDataset::create([
        'country_code' => $actor->country_code, 'output_name' => 'nha', 'version_number' => 2,
        'metadata' => ['dataset_key' => 'nha', 'fields' => $fields, 'quality' => ['status' => 'PASSED'], 'access_conditions' => $conditions],
        'records' => array_map(fn (array $data): array => ['data' => $data], $rows),
    ]);

    return [$round, $dataset, $grant];
}

function nhaRows(): array
{
    return [
        ['period' => '2024', 'geography' => 'national', 'expenditure_type' => 'CURRENT', 'value' => '100.00', 'HC' => 'HC.1.1', 'HC_version' => 'SHA-2011', 'HF' => 'HF.1.1', 'HF_version' => 'SHA-2011'],
        ['period' => '2024', 'geography' => 'national', 'expenditure_type' => 'CURRENT', 'value' => '0.00', 'HC' => 'HC.2', 'HC_version' => 'SHA-2011', 'HF' => 'HF.1.1', 'HF_version' => 'SHA-2011'],
        ['period' => '2024', 'geography' => 'national', 'expenditure_type' => 'CAPITAL', 'value' => '15.00', 'HC' => 'HC.1.1', 'HC_version' => 'SHA-2011'],
    ];
}

beforeEach(function () {
    $this->seed(IchaCodeListSeeder::class);
    $this->actor = User::factory()->administrator()->create();
});

test('NHA destinations show an honest empty account state', function () {
    $this->actingAs($this->actor)->get(route('applications.nha.dashboard'))
        ->assertSuccessful()->assertSee('No accessible SHA accounts')->assertDontSee('Recorded current health expenditure (CHE)');
    $this->get(route('applications.nha.tables'))
        ->assertSuccessful()->assertSee('No accessible SHA accounts');
});

test('one pinned input assembles a governed account shared by Tables and Dashboard and exports', function () {
    [$round, $dataset] = nhaJourney($this->actor, nhaRows());
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);
    expect($account->rows->where('expenditure_type', 'CURRENT')->first()->coordinate('HF'))->toBe('HF.1.1');
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Inpatient curative care')->assertSee('SHA-2011')
        ->assertSee('100.00')->assertSee('0.00')->assertSee('15.00')
        ->assertSee('Financing scheme (HF)')->assertSee('not an approved statistical release')
        ->assertSee('This prepared version is authoritative');
    $this->get(route('applications.nha.dashboard', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('100.00 ETB')->assertSee('15.00 ETB')->assertSee('HC: Ready · HF: Ready');
    $csv = $this->get(route('applications.nha.account.csv', $account));
    $csv->assertSuccessful()->assertDownload();
    expect($csv->streamedContent())->toContain('HF.1.1', '100.00', 'CAPITAL', 'not an approved statistical release', 'sha-account-v1');
    Storage::fake('local');
    $this->mock(NationalReportRenderer::class)->shouldReceive('render')->once()->andReturnUsing(function (string $html, string $id, string $path): string {
        expect($html)->toContain('not an approved statistical release', 'HF.1.1');
        Storage::disk('local')->put($path, '%PDF-1.4 test');

        return 'checksum';
    });
    $this->get(route('applications.nha.account.pdf', $account))->assertDownload();
});

test('missing HF is unavailable rather than zero, while recorded zero remains zero', function () {
    $actor = $this->actor;
    $rows = nhaRows();
    unset($rows[0]['HF'], $rows[0]['HF_version'], $rows[1]['HF'], $rows[1]['HF_version']);
    [$round, $dataset] = nhaJourney($actor, $rows);
    $account = app(ShaAccountService::class)->assembleFromExchange($actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);
    $this->actingAs($actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('HF classification or amount')->assertSee('Unclassified HF expenditure: 100.00')->assertSee('0.00')->assertDontSee('HF.1.1');
});

test('partial HF preserves classified amounts and shows unclassified expenditure separately', function () {
    $rows = nhaRows();
    $rows[1]['value'] = '20.00';
    unset($rows[1]['HF'], $rows[1]['HF_version']);
    [$round, $dataset] = nhaJourney($this->actor, $rows);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Partial')->assertSee('HF.1.1')->assertSee('Unclassified HF expenditure: 20.00');
    $csv = $this->get(route('applications.nha.account.csv', $account))->assertSuccessful();
    expect($csv->streamedContent())->toContain('Unclassified expenditure (not zero)', '120.00');
});

test('invalid classification and incompatible scope cannot assemble an account', function () {
    $actor = $this->actor;
    $rows = nhaRows();
    $rows[0]['HF'] = 'HF.999';
    [$round, $dataset] = nhaJourney($actor, $rows);
    expect(fn () => app(ShaAccountService::class)->assembleFromExchange($actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]))->toThrow(ValidationException::class);
    $this->actingAs($actor)->get(route('applications.nha.tables', ['account' => 'invalid']))->assertNotFound();
});

test('overlapping parent and child codes are rejected before creating a result', function () {
    $rows = nhaRows();
    $rows[1]['HC'] = 'HC.1';
    [$round, $dataset] = nhaJourney($this->actor, $rows);
    expect(fn () => app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]))->toThrow(ValidationException::class);
});

test('account inspection and exports recheck source use and export rights', function () {
    [$round, $dataset, $grant] = nhaJourney($this->actor, nhaRows(), restricted: true);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);
    $this->actingAs($this->actor)->get(route('applications.nha.account.csv', $account))->assertSuccessful();
    $grant->update(['operations' => ['access', 'transformation', 'reuse']]);
    $this->get(route('applications.nha.tables', ['account' => $account->id]))->assertSuccessful()->assertDontSee('Download working CSV');
    $this->get(route('applications.nha.account.csv', $account))->assertForbidden();
    $grant->update(['status' => 'REVOKED']);
    $this->get(route('applications.nha.tables', ['account' => $account->id]))->assertNotFound();
    $this->get(route('applications.nha.account.csv', $account))->assertForbidden();
    $this->actingAs(User::factory()->create())->get(route('applications.nha.dashboard'))->assertForbidden();
});

test('earlier account versions remain selectable when a new result is assembled', function () {
    [$round, $dataset] = nhaJourney($this->actor, nhaRows());
    $attributes = [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ];
    $service = app(ShaAccountService::class);
    $first = $service->assembleFromExchange($this->actor, [...$attributes, 'version' => 'sha-account-v1']);
    $second = $service->assembleFromExchange($this->actor, [...$attributes, 'version' => 'sha-account-v2']);

    $this->actingAs($this->actor)->get(route('applications.nha.dashboard', ['account' => $first->id]))
        ->assertSuccessful()->assertSee('sha-account-v1')->assertSee('sha-account-v2');
    $this->get(route('applications.nha.tables', ['account' => $second->id]))
        ->assertSuccessful()->assertSee('sha-account-v2')->assertSee('sha-account-v1');
    expect($first->fresh()->version)->toBe('sha-account-v1');
});

test('complementary pinned versions contribute distinct rows and retain per-input lineage', function () {
    [$round, $first] = nhaJourney($this->actor, [nhaRows()[0]], restricted: true);
    $second = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'nha-complement', 'version_number' => 1,
        'metadata' => [...$first->metadata, 'dataset_key' => 'nha-complement', 'provenance' => ['mappings' => ['HC' => 'v2']]],
        'records' => [['data' => nhaRows()[1], 'lineage' => ['warehouse_version_id' => 42]]],
    ]);
    $inputs = [
        ['exchange_dataset_id' => $first->id, 'role' => 'Government actuals', 'coverage' => 'Inpatient',
            'reason' => 'Government actual expenditure covers inpatient care.'],
        ['exchange_dataset_id' => $second->id, 'role' => 'Partner actuals', 'coverage' => 'Outpatient',
            'reason' => 'Partner actual expenditure covers outpatient care.'],
    ];
    $attributes = ['accounting_round_id' => $round->id, 'period' => '2024', 'geography' => 'national',
        'version' => 'sha-account-v1', 'inputs' => $inputs];
    $this->actingAs($this->actor)->get(route('workspace.sha.accounts.create', ['round' => $round->id]))
        ->assertSuccessful()->assertSee('Add complementary input');
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, $attributes);
    expect($account->rows)->toHaveCount(2)
        ->and($account->source_lineage)->toHaveCount(2)
        ->and($account->rows->last()->lineage)->toMatchArray(['exchange_version_id' => $second->id, 'row' => 1, 'upstream' => ['warehouse_version_id' => 42]])
        ->and($account->mapping_lineage[1]['mappings']['HC'])->toBe('v2');
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Government actuals')->assertSee('Outpatient');
    $this->get(route('applications.nha.account.csv', $account))->assertSuccessful()->assertDownload();
    expect($this->get(route('applications.nha.account.csv', $account))->streamedContent())->toContain('Partner actuals');

    ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'replacement', 'version_number' => 2,
        'metadata' => $second->metadata, 'records' => [['data' => [...nhaRows()[1], 'value' => '900.00']]],
    ]);
    expect($account->fresh()->rows->pluck('value')->all())->toBe(['100.00000000', '0.00000000']);
});

test('multi-input assembly rejects overlap and incompatible currency, basis, boundary and missing scope', function () {
    [$round, $first] = nhaJourney($this->actor, [nhaRows()[0]]);
    $attributes = ['accounting_round_id' => $round->id, 'period' => '2024', 'geography' => 'national',
        'version' => 'sha-account-v1', 'inputs' => [
            ['exchange_dataset_id' => $first->id, 'role' => 'Government actuals', 'coverage' => 'Inpatient', 'reason' => 'Actual government expenditure for inpatient care.'],
            ['exchange_dataset_id' => 0, 'role' => 'Partner actuals', 'coverage' => 'Outpatient', 'reason' => 'Actual partner expenditure for outpatient care.'],
        ]];
    $service = app(ShaAccountService::class);
    foreach ([
        'overlap' => [],
        'currency' => ['fields' => array_map(fn (array $field): array => $field['name'] === 'value' ? [...$field, 'currency' => 'USD'] : $field, $first->metadata['fields'])],
        'basis' => ['accounting_basis' => 'cash'],
        'data type' => ['data_type' => 'BUDGET_ALLOCATION'],
        'boundary' => ['expenditure_type' => 'CAPITAL'],
        'period' => [],
    ] as $case => $metadata) {
        $second = ExchangeDataset::create([
            'country_code' => $this->actor->country_code, 'output_name' => "second-{$case}", 'version_number' => 1,
            'metadata' => [...$first->metadata, ...$metadata],
            'records' => [['data' => $case === 'period' ? [...nhaRows()[0], 'period' => '2023'] : nhaRows()[0]]],
        ]);
        $attributes['inputs'][1]['exchange_dataset_id'] = $second->id;
        try {
            $service->assembleFromExchange($this->actor, $attributes);
            throw new LogicException("{$case} should block assembly");
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey('inputs');
        }
    }
    $distinct = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'same-population',
        'version_number' => 1, 'metadata' => $first->metadata, 'records' => [['data' => nhaRows()[1]]],
    ]);
    $attributes['inputs'][1]['exchange_dataset_id'] = $distinct->id;
    $attributes['inputs'][1]['coverage'] = $attributes['inputs'][0]['coverage'];
    expect(fn () => $service->assembleFromExchange($this->actor, $attributes))->toThrow(ValidationException::class);
});

test('every selected grant is rechecked for viewing and export after withdrawal', function () {
    [$round, $first] = nhaJourney($this->actor, [nhaRows()[0]]);
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['health_expenditure'], 'periods' => ['2024'], 'geographies' => ['national'],
        'operations' => ['access', 'transformation', 'reuse', 'export'],
    ]);
    $grant->authorizedUsers()->attach($this->actor->id);
    $second = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'restricted-complement', 'version_number' => 1,
        'metadata' => [...$first->metadata, 'access_conditions' => [['grant_id' => $grant->id,
            'scope' => ['concept' => 'health_expenditure', 'period' => '2024', 'geography' => 'national']]]],
        'records' => [['data' => nhaRows()[1]]],
    ]);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'period' => '2024', 'geography' => 'national',
        'version' => 'sha-account-v1', 'inputs' => [
            ['exchange_dataset_id' => $first->id, 'role' => 'Government', 'coverage' => 'Inpatient', 'reason' => 'Actual government evidence for inpatient care.'],
            ['exchange_dataset_id' => $second->id, 'role' => 'Partner', 'coverage' => 'Outpatient', 'reason' => 'Actual partner evidence for outpatient care.'],
        ],
    ]);
    $this->actingAs($this->actor)->get(route('applications.nha.account.csv', $account))->assertSuccessful();
    $grant->update(['operations' => ['access', 'transformation', 'reuse']]);
    $this->get(route('applications.nha.account.csv', $account))->assertForbidden();
    $grant->update(['operations' => ['access', 'transformation']]);
    expect(fn () => app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v2',
        'inputs' => [
            ['exchange_dataset_id' => $first->id, 'role' => 'Government', 'coverage' => 'Inpatient', 'reason' => 'Actual government evidence for inpatient care.'],
            ['exchange_dataset_id' => $second->id, 'role' => 'Partner', 'coverage' => 'Outpatient', 'reason' => 'Actual partner evidence for outpatient care.'],
        ],
    ]))->toThrow(HttpException::class);
    $grant->update(['status' => 'REVOKED']);
    $this->get(route('applications.nha.tables', ['account' => $account->id]))->assertNotFound();
    $this->get(route('applications.nha.account.csv', $account))->assertForbidden();
});

test('a newer version of one selected input makes the historical account ineligible for approval', function () {
    [$round, $sample] = nhaJourney($this->actor, [nhaRows()[0]]);
    $edition = ExchangeDatasetEdition::create([
        'country_code' => $this->actor->country_code, 'dataset_key' => 'inpatient-actuals',
        'coverage' => '2024 national inpatient', 'last_version' => 1,
    ]);
    $first = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'inpatient-actuals',
        'exchange_dataset_edition_id' => $edition->id, 'version_number' => 1,
        'metadata' => $sample->metadata, 'records' => [['data' => nhaRows()[0]]],
    ]);
    $second = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'outpatient-actuals',
        'version_number' => 1, 'metadata' => $sample->metadata, 'records' => [['data' => nhaRows()[1]]],
    ]);
    $service = app(ShaAccountService::class);
    $account = $service->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'period' => '2024', 'geography' => 'national',
        'version' => 'sha-account-v1', 'inputs' => [
            ['exchange_dataset_id' => $first->id, 'role' => 'Government', 'coverage' => 'Inpatient', 'reason' => 'Actual government inpatient expenditure.'],
            ['exchange_dataset_id' => $second->id, 'role' => 'Partner', 'coverage' => 'Outpatient', 'reason' => 'Actual partner outpatient expenditure.'],
        ],
    ]);
    $service->verifyExchangeAccess($account, $this->actor);
    ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'inpatient-actuals',
        'exchange_dataset_edition_id' => $edition->id, 'version_number' => 2,
        'metadata' => $sample->metadata, 'records' => [['data' => [...nhaRows()[0], 'value' => '120.00']]],
    ]);
    expect(fn () => $service->verifyExchangeAccess($account, $this->actor))->toThrow(ValidationException::class);
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Input version updated')->assertSee('100.00');
    expect($account->fresh()->rows->first()->value)->toBe('100.00000000');
});

test('current and capital records remain separate across complementary inputs', function () {
    [$round, $current] = nhaJourney($this->actor, [nhaRows()[0]]);
    $capital = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'capital',
        'version_number' => 1, 'metadata' => [...$current->metadata, 'expenditure_type' => 'CAPITAL'],
        'records' => [['data' => nhaRows()[2]]],
    ]);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'period' => '2024', 'geography' => 'national',
        'version' => 'sha-account-v1', 'inputs' => [
            ['exchange_dataset_id' => $current->id, 'role' => 'Current', 'coverage' => 'Current care', 'reason' => 'Observed current health care spending.'],
            ['exchange_dataset_id' => $capital->id, 'role' => 'Capital', 'coverage' => 'Capital investment', 'reason' => 'Observed capital health investment.'],
        ],
    ]);
    $this->actingAs($this->actor)->get(route('applications.nha.dashboard', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('100.00 ETB')->assertSee('15.00 ETB');
});
