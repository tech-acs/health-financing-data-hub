<?php

use App\Http\Middleware\PersistAccountingRound;
use App\Models\ExchangeDataset;
use App\Models\ExchangeDatasetEdition;
use App\Models\IchaClassification;
use App\Models\ReportingPeriod;
use App\Models\ShaAccount;
use App\Models\ShaAccountRow;
use App\Models\SiteSetting;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceRow;
use App\Models\StagedSource;
use App\Models\User;
use App\Services\AccountingRoundService;
use App\Services\NationalReportRenderer;
use App\Services\NhaAccountResultService;
use App\Services\ShaAccountService;
use Database\Seeders\IchaCodeListSeeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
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
    $fields[] = ['name' => 'HP', 'type' => 'string', 'meaning' => 'SHA 2011 health care provider'];
    $fields[] = ['name' => 'HP_version', 'type' => 'string', 'meaning' => 'SHA classification version'];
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

function nhaRevenueDataset(User $actor, array $rows, array $conditions = []): ExchangeDataset
{
    $fields = [
        ['name' => 'period', 'type' => 'string', 'meaning' => 'reporting period'],
        ['name' => 'geography', 'type' => 'string', 'meaning' => 'reporting geography'],
        ['name' => 'value', 'type' => 'decimal', 'meaning' => 'financing scheme revenue amount', 'currency' => 'ETB'],
        ['name' => 'FS', 'type' => 'string', 'meaning' => 'SHA 2011 financing source'],
        ['name' => 'FS_version', 'type' => 'string', 'meaning' => 'SHA classification version'],
        ['name' => 'HF', 'type' => 'string', 'meaning' => 'SHA 2011 health financing scheme'],
        ['name' => 'HF_version', 'type' => 'string', 'meaning' => 'SHA classification version'],
    ];

    return ExchangeDataset::create([
        'country_code' => $actor->country_code, 'output_name' => 'scheme-revenue', 'version_number' => 1,
        'metadata' => ['dataset_key' => 'scheme-revenue', 'data_type' => 'REVENUE', 'accounting_basis' => 'cash', 'coverage_status' => 'COMPLETE',
            'fields' => $fields, 'quality' => ['status' => 'PASSED'], 'access_conditions' => $conditions],
        'records' => array_map(fn (array $row): array => ['data' => $row], $rows),
    ]);
}

function nhaRevenueRow(string $source = 'FS.1', string $scheme = 'HF.1.1', string $value = '130.00'): array
{
    return ['period' => '2024', 'geography' => 'national', 'value' => $value,
        'FS' => $source, 'FS_version' => 'SHA-2011', 'HF' => $scheme, 'HF_version' => 'SHA-2011'];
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

test('working account downloads use site precision while preserving source amounts', function () {
    SiteSetting::query()->create(['country_code' => $this->actor->country_code, 'key' => 'currency_decimal_places', 'value' => '3']);
    $rows = nhaRows();
    $rows[0]['value'] = '1234.5678';
    [$round, $dataset] = nhaJourney($this->actor, $rows);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);

    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('1,234.568');
    $csv = $this->get(route('applications.nha.account.csv', $account))->streamedContent();
    expect($csv)->toContain('1234.568')->not->toContain(',1234.5678,')
        ->and($account->rows->pluck('value')->contains('1234.56780000'))->toBeTrue();
    $pdf = view('pages.health-accounts.account-result-pdf', ['result' => app(NhaAccountResultService::class)->result($account)])->render();
    expect($pdf)->toContain('1,234.568');
});

test('dashboard summarizes the selected single-input account and its table coverage', function () {
    [$round, $dataset] = nhaJourney($this->actor, nhaRows());
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);

    $this->actingAs($this->actor)->get(route('applications.nha.dashboard', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('100.00 ETB')->assertSee('15.00 ETB')
        ->assertSee('Inpatient curative care')->assertSee('HF.1.1')->assertSee('SHA-2011')
        ->assertSee('Financing scheme by function (HF × HC): Ready')
        ->assertDontSee('Financing scheme by provider (HF × HP): Unavailable')
        ->assertSee("Pinned warehouse input #{$dataset->id}")->assertSee('version 2')
        ->assertSee('Account status: DRAFT')->assertSee('Other dimensions appear when their source evidence is available');
});

test('dashboard reports partial classification and account limitations without a confident share', function () {
    $rows = nhaRows();
    $rows[1]['value'] = '20.00';
    unset($rows[1]['HF'], $rows[1]['HF_version']);
    [$round, $dataset] = nhaJourney($this->actor, $rows);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);
    $account->update(['is_partial' => true, 'partial_scope' => ['population' => 'Urban only'], 'limitations' => ['Private sector is incomplete']]);
    app(ShaAccountService::class)->reconcile($account, 999);

    $this->actingAs($this->actor)->get(route('applications.nha.dashboard', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('120.00 ETB')->assertSee('Partial coverage')
        ->assertSee('Unclassified HF expenditure: 20.00 ETB')
        ->assertSee('Private sector is incomplete')->assertSee('The account has partial coverage.')
        ->assertSee('Urban only')->assertSee('Account reconciliation')->assertSee('FAIL')
        ->assertDontSee('% of CHE');
});

test('dashboard excludes accounts whose source authorization is revoked', function () {
    [$round, $dataset, $grant] = nhaJourney($this->actor, nhaRows(), restricted: true);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);
    $grant->update(['status' => 'REVOKED']);

    $this->actingAs($this->actor)->get(route('applications.nha.dashboard'))
        ->assertSuccessful()->assertSee('No accessible SHA accounts')->assertDontSee('100.00 ETB');
    $this->get(route('applications.nha.dashboard', ['account' => $account->id]))->assertNotFound();
});

test('financing by function reports jointly classified evidence and reconciles', function () {
    [$round, $dataset] = nhaJourney($this->actor, nhaRows());
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);

    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Financing scheme by function (HF × HC)')
        ->assertViewHas('result', fn (array $result): bool => $result['hf_hc']['status'] === 'Ready'
            && $result['hf_hc']['total'] === '100.00'
            && $result['hf_hc']['rows']['SHA-2011:HF.1.1']['cells'] === ['SHA-2011:HC.1.1' => '100.00', 'SHA-2011:HC.2' => '0.00']
            && $result['hf_hc']['rows']['SHA-2011:HF.1.1']['total'] === $result['che']
            && $result['hf_hc']['column_totals'] === ['SHA-2011:HC.1.1' => '100.00', 'SHA-2011:HC.2' => '0.00']);
    expect($this->get(route('applications.nha.account.csv', $account))->streamedContent())
        ->toContain('HF x HC', 'HF.1.1 / HC.1.1');
});

test('function by provider reconciles joint current expenditure including actual zero', function () {
    $rows = nhaRows();
    $rows[0] += ['HP' => 'HP.1', 'HP_version' => 'SHA-2011', 'service_description' => 'Inpatient detail'];
    $rows[1] += ['HP' => 'HP.2', 'HP_version' => 'SHA-2011'];
    [$round, $dataset] = nhaJourney($this->actor, $rows);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);

    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Health-care function by provider (HC × HP)')->assertSee('Inpatient detail')
        ->assertViewHas('result', fn (array $result): bool => $result['hc_hp']['status'] === 'Ready'
            && $result['hc_hp']['total'] === $result['che']
            && $result['capital'] === '15.00'
            && $result['hc_hp']['rows']['SHA-2011:HC.1.1']['cells']['SHA-2011:HP.1'] === '100.00'
            && $result['hc_hp']['rows']['SHA-2011:HC.2']['cells']['SHA-2011:HP.2'] === '0.00'
            && $result['hc_hp']['column_totals'] === ['SHA-2011:HP.1' => '100.00', 'SHA-2011:HP.2' => '0.00']);
});

test('function by provider never combines independently classified evidence', function () {
    $account = ShaAccount::factory()->create(['created_by_user_id' => $this->actor->id]);
    ShaAccountRow::factory()->withCoordinates(['HP' => 'HP.1'])->create([
        'sha_account_id' => $account->id, 'value' => '100.00',
    ]);
    ShaAccountRow::factory()->withCoordinates(['HC' => 'HC.2'])->create([
        'sha_account_id' => $account->id, 'value' => '20.00',
    ]);

    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertViewHas('result', fn (array $result): bool => $result['hc_hp']['status'] === 'Unavailable'
            && $result['hc_hp']['total'] === null && $result['hc_hp']['rows'] === []
            && $result['hc_hp']['unclassified'] === '120.00');
});

test('function by provider does not treat an unavailable joint amount as zero', function () {
    $account = ShaAccount::factory()->create(['created_by_user_id' => $this->actor->id]);
    foreach (['100.00', null] as $value) {
        ShaAccountRow::factory()->withCoordinates(['HC' => 'HC.1.1', 'HP' => 'HP.1'])->create([
            'sha_account_id' => $account->id, 'value' => $value,
        ]);
    }

    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('jointly classified amount unavailable')
        ->assertViewHas('result', fn (array $result): bool => $result['hc_hp']['status'] === 'Partial'
            && $result['hc_hp']['rows']['SHA-2011:HC.1.1']['cells']['SHA-2011:HP.1'] === 'Unavailable'
            && $result['hc_hp']['rows']['SHA-2011:HC.1.1']['total'] === 'Unavailable'
            && $result['hc_hp']['column_totals']['SHA-2011:HP.1'] === 'Unavailable'
            && $result['hc_hp']['total'] === 'Unavailable');
});

test('financing by function is not partial because provider coverage differs', function () {
    $rows = nhaRows();
    $rows[1]['value'] = '20.00';
    $rows[0] += ['HP' => 'HP.1', 'HP_version' => 'SHA-2011'];
    [$round, $dataset] = nhaJourney($this->actor, $rows);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertViewHas('result', fn (array $result): bool => $result['hf_hc']['status'] === 'Ready'
            && $result['hf_hc']['total'] === '120.00' && $result['che'] === '120.00');
});

test('financing by function retains the source details behind grouped other expenditure', function () {
    $rows = array_slice(nhaRows(), 0, 2);
    $rows[0] = [...$rows[0], 'HC' => 'HC.9', 'value' => '40.00', 'service_description' => 'Community outreach'];
    $rows[1] = [...$rows[1], 'HC' => 'HC.9', 'value' => '60.00', 'service_description' => 'Mobile screening'];
    [$round, $dataset] = nhaJourney($this->actor, $rows);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);

    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('HC.9')->assertSee('Community outreach')->assertSee('Mobile screening')
        ->assertViewHas('result', fn (array $result): bool => array_column($result['hf_hc']['details'], 'amount') === ['40.00', '60.00']);
    expect($this->get(route('applications.nha.account.csv', $account))->streamedContent())
        ->toContain('Community outreach', 'Mobile screening', 'HF.1.1 / HC.9');
    Storage::fake('local');
    $this->mock(NationalReportRenderer::class)->shouldReceive('render')->once()->andReturnUsing(function (string $html, string $id, string $path): string {
        expect($html)->toContain('Community outreach', 'Mobile screening', 'HC.9');
        Storage::disk('local')->put($path, '%PDF-1.4 test');

        return 'checksum';
    });
    $this->get(route('applications.nha.account.pdf', $account))->assertDownload();
});

test('historical account source details remain subject to access and export authorization', function () {
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['health_expenditure'], 'periods' => ['2024'], 'geographies' => ['national'],
        'operations' => ['access', 'transformation', 'reuse', 'export'],
    ]);
    $grant->authorizedUsers()->attach($this->actor->id);
    $staged = StagedSource::factory()->create(['source_authorization_grant_id' => $grant->id]);
    $source = SourceRow::factory()->create([
        'staged_source_id' => $staged->id, 'concept' => 'health_expenditure',
        'source_label' => 'Historical community service',
        'raw_payload' => ['service_detail' => 'Historical community service'],
    ]);
    $lineage = ['staged_source_id' => $staged->staged_source_id, 'source_row_id' => $source->source_row_id];
    $account = ShaAccount::factory()->create(['source_lineage' => [$lineage], 'created_by_user_id' => $this->actor->id]);
    ShaAccountRow::factory()->withCoordinates(['HF' => 'HF.1.1', 'HC' => 'HC.9'])->create([
        'sha_account_id' => $account->id, 'lineage' => $lineage, 'value' => '25.00',
    ]);

    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Historical community service');
    expect($this->get(route('applications.nha.account.csv', $account))->streamedContent())->toContain('Historical community service');
    $grant->update(['status' => 'REVOKED']);
    $this->get(route('applications.nha.tables', ['account' => $account->id]))->assertNotFound();
    $this->get(route('applications.nha.account.csv', $account))->assertForbidden();
    $this->get(route('applications.nha.account.pdf', $account))->assertForbidden();
});

test('financing by function reports failed account reconciliation', function () {
    [$round, $dataset] = nhaJourney($this->actor, nhaRows());
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
        'expected_total' => '999',
    ]);
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Account reconciliation')
        ->assertViewHas('result', fn (array $result): bool => $result['hf_hc']['status'] === 'Partial'
            && $result['hf_hc']['total'] === '100.00'
            && collect($result['hf_hc']['findings'])->contains(fn (string $finding): bool => str_contains($finding, 'FAIL')));
});

test('financing by function identifies incomplete complementary evidence without inventing cells', function () {
    $rows = nhaRows();
    $rows[1]['value'] = '20.00';
    $rows[1]['service_description'] = 'Unclassified mobile services';
    unset($rows[1]['HF'], $rows[1]['HF_version']);
    [$round, $first] = nhaJourney($this->actor, [$rows[0]]);
    $second = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'function-only', 'version_number' => 1,
        'metadata' => $first->metadata, 'records' => [['data' => $rows[1]]],
    ]);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'inputs' => [
            ['exchange_dataset_id' => $first->id, 'role' => 'Inpatient', 'coverage' => 'Inpatient', 'reason' => 'Inpatient expenditure evidence.'],
            ['exchange_dataset_id' => $second->id, 'role' => 'Other', 'coverage' => 'Other care', 'reason' => 'Other expenditure evidence.'],
        ],
    ]);

    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee("input #{$second->id} row 1: missing HF")->assertSee('Unclassified mobile services')
        ->assertViewHas('result', fn (array $result): bool => $result['che'] === '120.00'
            && $result['hf_hc']['status'] === 'Partial'
            && $result['hf_hc']['total'] === '100.00'
            && $result['hf_hc']['unclassified'] === '20.00'
            && count($result['hf_hc']['columns']) === 1);
    expect($this->get(route('applications.nha.account.csv', $account))->streamedContent())
        ->toContain('HF x HC', 'Unclassified joint expenditure', '20.00', 'Unclassified mobile services');
});

test('financing by function is unavailable when no current row has both dimensions', function () {
    $rows = nhaRows();
    unset($rows[0]['HF'], $rows[0]['HF_version'], $rows[1]['HF'], $rows[1]['HF_version']);
    $rows[0]['service_description'] = 'Unavailable table detail';
    $rows[1]['value'] = '0.004';
    [$round, $dataset] = nhaJourney($this->actor, array_slice($rows, 0, 2));
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Unavailable table detail')->assertViewHas('result', fn (array $result): bool => $result['hf_hc']['status'] === 'Unavailable'
            && $result['hf_hc']['rows'] === [] && $result['hf_hc']['total'] === null
            && $result['hf_hc']['details'][1]['amount'] === '0.004');
});

test('financing by provider uses jointly classified account evidence', function () {
    $rows = nhaRows();
    $rows[0] += ['HP' => 'HP.1', 'HP_version' => 'SHA-2011'];
    $rows[1] += ['HP' => 'HP.2', 'HP_version' => 'SHA-2011'];
    [$round, $dataset] = nhaJourney($this->actor, $rows);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);

    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Financing scheme by provider (HF × HP)')
        ->assertSee('Jointly classified total: 100.00')
        ->assertViewHas('result', function (array $result): bool {
            $cross = $result['hf_hp'];

            return $cross['status'] === 'Ready'
                && $cross['total'] === '100.00'
                && $cross['rows']['SHA-2011:HF.1.1']['cells'] === ['SHA-2011:HP.1' => '100.00', 'SHA-2011:HP.2' => '0.00']
                && $cross['rows']['SHA-2011:HF.1.1']['total'] === '100.00'
                && $cross['column_totals'] === ['SHA-2011:HP.1' => '100.00', 'SHA-2011:HP.2' => '0.00'];
        });
    expect($this->get(route('applications.nha.account.csv', $account))->streamedContent())
        ->toContain('HF x HP', 'HF.1.1 / HP.1', 'Jointly classified total');
});

test('cross-table does not combine separate marginal classifications from complementary inputs', function () {
    $rows = nhaRows();
    unset($rows[0]['HF'], $rows[0]['HF_version']);
    $rows[0] += ['HP' => 'HP.1', 'HP_version' => 'SHA-2011'];
    $rows[1]['value'] = '20.00';
    [$round, $first] = nhaJourney($this->actor, [$rows[0]]);
    $second = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'hf-only', 'version_number' => 1,
        'metadata' => $first->metadata, 'records' => [['data' => $rows[1]]],
    ]);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'inputs' => [
            ['exchange_dataset_id' => $first->id, 'role' => 'Inpatient', 'coverage' => 'Inpatient', 'reason' => 'Inpatient expenditure evidence.'],
            ['exchange_dataset_id' => $second->id, 'role' => 'Other', 'coverage' => 'Other care', 'reason' => 'Other expenditure evidence.'],
        ],
    ]);
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Unclassified joint expenditure: 120.00')
        ->assertSee("input #{$first->id} row 1: missing HF")
        ->assertSee("input #{$second->id} row 1: missing HP")
        ->assertViewHas('result', fn (array $result): bool => $result['hf_hp']['status'] === 'Unavailable' && $result['hf_hp']['rows'] === [] && $result['hf_hp']['total'] === null);
});

test('cross-table retains the precision needed for its displayed totals', function () {
    $rows = nhaRows();
    $rows[0]['value'] = '0.005';
    $rows[1]['value'] = '0.005';
    $rows[0] += ['HP' => 'HP.1', 'HP_version' => 'SHA-2011'];
    $rows[1] += ['HP' => 'HP.2', 'HP_version' => 'SHA-2011'];
    [$round, $dataset] = nhaJourney($this->actor, $rows);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('additional decimal places')
        ->assertViewHas('result', fn (array $result): bool => $result['hf_hp']['total'] === '0.010'
            && $result['hf_hp']['column_totals'] === ['SHA-2011:HP.1' => '0.005', 'SHA-2011:HP.2' => '0.005']);
});

test('cross-table identifies partial account coverage and failed reconciliation', function () {
    $rows = nhaRows();
    $rows[0] += ['HP' => 'HP.1', 'HP_version' => 'SHA-2011'];
    $rows[1] += ['HP' => 'HP.2', 'HP_version' => 'SHA-2011'];
    [$round, $dataset] = nhaJourney($this->actor, $rows);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);
    $account->update(['is_partial' => true]);
    app(ShaAccountService::class)->reconcile($account, 999);
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('The account has partial coverage.')
        ->assertSee('Account reconciliation')
        ->assertViewHas('result', fn (array $result): bool => $result['hf_hp']['status'] === 'Partial');
});

test('cross-table reports partial joint coverage from multiple inputs', function () {
    $rows = nhaRows();
    $rows[0] += ['HP' => 'HP.1', 'HP_version' => 'SHA-2011'];
    $rows[1]['value'] = '20.00';
    [$round, $first] = nhaJourney($this->actor, [$rows[0]]);
    $second = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'missing-joint', 'version_number' => 1,
        'metadata' => $first->metadata, 'records' => [['data' => $rows[1]]],
    ]);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'inputs' => [
            ['exchange_dataset_id' => $first->id, 'role' => 'Inpatient', 'coverage' => 'Inpatient', 'reason' => 'Inpatient expenditure evidence.'],
            ['exchange_dataset_id' => $second->id, 'role' => 'Other', 'coverage' => 'Other care', 'reason' => 'Other expenditure evidence.'],
        ],
    ]);
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Jointly classified total: 100.00')->assertSee('Unclassified joint expenditure: 20.00')
        ->assertViewHas('result', fn (array $result): bool => $result['che'] === '120.00' && $result['hf_hp']['status'] === 'Partial'
            && $result['hc_hp']['status'] === 'Partial' && $result['hc_hp']['total'] === '100.00'
            && $result['hc_hp']['unclassified'] === '20.00'
            && count($result['hc_hp']['columns']) === 1);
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
        ->assertSuccessful()->assertSee('100.00 ETB')->assertSee('15.00 ETB')->assertSee('Explore the classifications supported by this account');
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
        ->assertSuccessful()->assertSee('No recorded expenditure has an HF classification')->assertSee('Unclassified HF expenditure: 100.00')->assertSee('0.00')->assertDontSee('HF.1.1');
});

test('provider evidence is attached to account rows and reported with current expenditure and zero', function () {
    $rows = nhaRows();
    $rows[0] += ['HP' => 'HP.1', 'HP_version' => 'SHA-2011'];
    $rows[1] += ['HP' => 'HP.2', 'HP_version' => 'SHA-2011'];
    [$round, $dataset, $grant] = nhaJourney($this->actor, $rows, restricted: true);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);
    $first = $account->rows->first(fn ($row) => ($row->lineage['row'] ?? null) === 1);
    expect($first->coordinate('HP'))->toBe('HP.1')
        ->and($first->coordinateVersion('HP'))->toBe('SHA-2011');
    $result = app(NhaAccountResultService::class)->result($account);
    expect($result['che'])->toBe('100.00')
        ->and($result['capital'])->toBe('15.00')
        ->and($result['hp']['status'])->toBe('Ready')
        ->and(array_column($result['hp']['rows'], 'amount'))->toBe(['100.00', '0.00']);
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Health-care provider (HP)')->assertSee('Hospitals')
        ->assertSee('100.00')->assertSee('0.00')->assertSee('15.00');
    $csv = $this->get(route('applications.nha.account.csv', $account))->streamedContent();
    expect($csv)->toContain('HP.1', 'Hospitals', 'HP.2', '0.00');
    $grant->update(['status' => 'REVOKED']);
    $this->get(route('applications.nha.tables', ['account' => $account->id]))->assertNotFound();
    $this->get(route('applications.nha.account.csv', $account))->assertForbidden();
});

test('complementary inputs supply provider classifications and missing coverage identifies its source row', function () {
    $rows = nhaRows();
    $rows[0] += ['HP' => 'HP.1', 'HP_version' => 'SHA-2011'];
    $rows[1]['value'] = '20.00';
    $rows[1] += ['HP' => 'HP.2', 'HP_version' => 'SHA-2011'];
    [$round, $first] = nhaJourney($this->actor, [$rows[0]]);
    $second = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'provider-complement', 'version_number' => 1,
        'metadata' => $first->metadata, 'records' => [['data' => $rows[1]]],
    ]);
    $attributes = [
        'accounting_round_id' => $round->id, 'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'inputs' => [
            ['exchange_dataset_id' => $first->id, 'role' => 'Inpatient', 'coverage' => 'Inpatient', 'reason' => 'Inpatient expenditure evidence.'],
            ['exchange_dataset_id' => $second->id, 'role' => 'Other', 'coverage' => 'Other care', 'reason' => 'Other expenditure evidence.'],
        ],
    ];
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, $attributes);
    $result = app(NhaAccountResultService::class)->result($account);
    expect($result['che'])->toBe('120.00')->and($result['hp']['status'])->toBe('Ready')
        ->and(array_column($result['hp']['rows'], 'amount'))->toBe(['100.00', '20.00']);
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Jointly classified total: 120.00')
        ->assertViewHas('result', fn (array $result): bool => $result['hf_hp']['status'] === 'Ready'
            && $result['hf_hp']['total'] === '120.00'
            && $result['hf_hp']['column_totals'] === ['SHA-2011:HP.1' => '100.00', 'SHA-2011:HP.2' => '20.00']
            && $result['hc_hp']['status'] === 'Ready' && $result['hc_hp']['total'] === $result['che']
            && $result['hc_hp']['column_totals'] === ['SHA-2011:HP.1' => '100.00', 'SHA-2011:HP.2' => '20.00']
            && $result['hc_hp']['rows']['SHA-2011:HC.2']['total'] === '20.00');

    unset($rows[1]['HP'], $rows[1]['HP_version']);
    $missing = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'provider-missing', 'version_number' => 1,
        'metadata' => $first->metadata, 'records' => [['data' => $rows[1]]],
    ]);
    $attributes['inputs'][1]['exchange_dataset_id'] = $missing->id;
    $attributes['version'] = 'sha-account-v2';
    $partial = app(ShaAccountService::class)->assembleFromExchange($this->actor, $attributes);
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $partial->id]))
        ->assertSuccessful()->assertSee("input #{$missing->id} row 1: missing HP code and version")
        ->assertSee('Unclassified HP expenditure: 20.00');
});

test('provider gaps, unknown codes and mixed levels are reported without a complete provider total', function () {
    $rows = nhaRows();
    $rows[0] += ['HP' => 'HP.1', 'HP_version' => 'SHA-2011'];
    $rows[1]['value'] = '20.00';
    $rows[1] += ['HP' => 'HP.999', 'HP_version' => 'SHA-2011'];
    [$round, $dataset] = nhaJourney($this->actor, $rows);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $dataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('HP.999')->assertSee('Unclassified HP expenditure: 20.00')
        ->assertSee('not a complete HP total');

    $rows[1]['HP'] = 'HP.1.1';
    $anotherDataset = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'nha-mixed', 'version_number' => 1,
        'metadata' => $dataset->metadata, 'records' => array_map(fn (array $data): array => ['data' => $data], $rows),
    ]);
    $another = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $anotherDataset->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v2',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);
    $this->get(route('applications.nha.tables', ['account' => $another->id]))
        ->assertSuccessful()->assertSee('Mixed parent/child provider codes HP.1 and HP.1.1')
        ->assertSee('not a complete HP total');
});

test('provider codes are not assigned when the input field meanings are unverified', function () {
    $rows = nhaRows();
    $rows[0] += ['HP' => 'HP.1', 'HP_version' => 'SHA-2011'];
    [$round, $dataset] = nhaJourney($this->actor, $rows);
    $unverified = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'unverified-provider-fields', 'version_number' => 1,
        'metadata' => [...$dataset->metadata, 'fields' => array_map(
            fn (array $field): array => $field['name'] === 'HP' ? [...$field, 'meaning' => 'Unrelated field'] : $field,
            $dataset->metadata['fields'],
        )],
        'records' => array_map(fn (array $data): array => ['data' => $data], $rows),
    ]);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $unverified->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This prepared version is authoritative for this scope.',
    ]);
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('does not declare HP and HP_version')
        ->assertSee('Unclassified HP expenditure: 100.00');
    expect(app(NhaAccountResultService::class)->result($account)['hp']['status'])->toBe('Unavailable');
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

test('revenue evidence cannot be assembled as expenditure even when it has expenditure-shaped fields', function () {
    [$round, $dataset] = nhaJourney($this->actor, nhaRows());
    $revenue = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'revenue', 'version_number' => 1,
        'metadata' => [...$dataset->metadata, 'data_type' => 'REVENUE'],
        'records' => $dataset->records,
    ]);

    expect(fn () => app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $revenue->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'This version contains financing scheme revenue.',
    ]))->toThrow(ValidationException::class);
});

test('pinned revenue versions produce a separate FS by HF table without increasing CHE', function () {
    [$round, $expenditure] = nhaJourney($this->actor, nhaRows());
    $first = nhaRevenueDataset($this->actor, [nhaRevenueRow()]);
    $second = nhaRevenueDataset($this->actor, [nhaRevenueRow('FS.2', 'HF.2', '20.00')]);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $expenditure->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'Expenditure version covers the recorded services.',
        'revenue_inputs' => [
            ['exchange_dataset_id' => $first->id, 'coverage' => 'Public revenue', 'reason' => 'Government scheme revenues are observed.'],
            ['exchange_dataset_id' => $second->id, 'coverage' => 'Insurance revenue', 'reason' => 'Insurance scheme revenues are observed.'],
        ],
    ]);

    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Financing revenues by source and scheme')
        ->assertSee('Revenue differs from recorded CHE')
        ->assertViewHas('result', fn (array $result): bool => $result['che'] === '100.00'
            && $result['fs_hf']['total'] === '150.00' && $result['fs_hf']['status'] === 'Ready'
            && $result['fs_hf']['rows']['SHA-2011:FS.1']['cells']['SHA-2011:HF.1.1'] === '130.00'
            && $result['fs_hf']['column_totals']['SHA-2011:HF.2'] === '20.00');
    expect($account->reconciliationChecks->firstWhere('check_type', 'matrix_hf_fs_revenue')->status->value)->toBe('PASS');
    expect($this->get(route('applications.nha.account.csv', $account))->streamedContent())
        ->toContain('FS x HF revenue', 'Financing revenue (not CHE)', '150.00');
});

test('revenue records sharing an FS by HF cell are rejected before assembly', function () {
    [$round, $expenditure] = nhaJourney($this->actor, nhaRows());
    $revenue = nhaRevenueDataset($this->actor, [
        nhaRevenueRow('FS.1', 'HF.1.1', '30.00'),
        nhaRevenueRow('FS.1', 'HF.1.1', '20.00'),
    ]);
    expect(fn () => app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $expenditure->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'Expenditure version covers the recorded services.',
        'revenue_inputs' => [
            ['exchange_dataset_id' => $revenue->id, 'coverage' => 'Scheme revenue', 'reason' => 'Two distinct revenue records fund the same scheme.'],
        ],
    ]))->toThrow(ValidationException::class, 'Overlapping FS × HF revenue cells');
});

test('revenue-only account leaves CHE unavailable instead of manufacturing expenditure', function () {
    [$round] = nhaJourney($this->actor, nhaRows());
    $revenue = nhaRevenueDataset($this->actor, [nhaRevenueRow()]);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'period' => '2024', 'geography' => 'national',
        'version' => 'sha-account-v1', 'revenue_inputs' => [
            ['exchange_dataset_id' => $revenue->id, 'coverage' => 'National', 'reason' => 'Observed scheme revenue for this round.'],
        ],
    ]);

    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Financing revenue total: 130.00')
        ->assertViewHas('result', fn (array $result): bool => $result['che'] === null
            && $result['hc']['status'] === 'Unavailable'
            && $result['currency'] === 'ETB'
            && $result['fs_hf']['total'] === '130.00');
    expect(app(ShaAccountService::class)->runQualityChecks($account)->pluck('code')->all())
        ->toContain('revenue_only_no_che')->not->toContain('structure_missing_rows');
    app(ShaAccountService::class)->submitForReview($account, $this->actor);
    expect($account->fresh()->status->value)->toBe('REVIEW');
});

test('incomplete revenue coverage is marked partial with an explicit finding', function () {
    [$round, $expenditure] = nhaJourney($this->actor, nhaRows());
    $complete = nhaRevenueDataset($this->actor, [nhaRevenueRow()]);
    $partial = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'partial-revenue',
        'metadata' => [...$complete->metadata, 'coverage_status' => 'PARTIAL'], 'records' => $complete->records,
    ]);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $expenditure->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'The selected version records actual expenditure.',
        'revenue_inputs' => [['exchange_dataset_id' => $partial->id, 'coverage' => 'Public schemes only',
            'reason' => 'Insurance scheme revenue is not included.']],
    ]);
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Financing-revenue input coverage has not been verified as complete')
        ->assertViewHas('result', fn (array $result): bool => $result['fs_hf']['status'] === 'Partial'
            && $result['fs_hf']['total'] === '130.00' && $result['che'] === '100.00');
});

test('analyst can choose a pinned revenue version in the account form', function () {
    [$round, $expenditure] = nhaJourney($this->actor, nhaRows());
    $revenue = nhaRevenueDataset($this->actor, [nhaRevenueRow()]);
    $this->withSession([PersistAccountingRound::SESSION_KEY => $round->id]);

    Livewire::actingAs($this->actor)->test('pages::health-accounts.accounts.index')
        ->set('view', 'create')
        ->set('period', '2024')
        ->set('geography', 'national')
        ->set('exchangeDatasetId', (string) $expenditure->id)
        ->set('sourceSelectionReason', 'The selected version records actual expenditure.')
        ->call('addRevenueInput')
        ->assertSee('Financing revenue (FS × HF)')
        ->set('revenueInputs.0.exchange_dataset_id', (string) $revenue->id)
        ->set('revenueInputs.0.coverage', 'National')
        ->set('revenueInputs.0.reason', 'Observed revenue for this accounting period.')
        ->call('assemble')
        ->assertHasNoErrors();

    $account = ShaAccount::query()->latest('id')->firstOrFail();
    $this->actingAs($this->actor)->get(route('applications.nha.tables', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('Financing revenue total: 130.00');
});

test('overlapping or incompletely classified revenue cannot manufacture a table', function () {
    [$round, $expenditure] = nhaJourney($this->actor, nhaRows());
    $first = nhaRevenueDataset($this->actor, [nhaRevenueRow()]);
    $overlap = nhaRevenueDataset($this->actor, [nhaRevenueRow(value: '50.00')]);
    $attributes = [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $expenditure->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'Expenditure version covers the recorded services.',
        'revenue_inputs' => [
            ['exchange_dataset_id' => $first->id, 'coverage' => 'National', 'reason' => 'Observed financing scheme revenue.'],
            ['exchange_dataset_id' => $overlap->id, 'coverage' => 'National', 'reason' => 'Competing financing scheme revenue.'],
        ],
    ];
    expect(fn () => app(ShaAccountService::class)->assembleFromExchange($this->actor, $attributes))
        ->toThrow(ValidationException::class);
    $unclassified = nhaRevenueDataset($this->actor, [array_diff_key(nhaRevenueRow(), array_flip(['FS', 'FS_version']))]);
    $attributes['revenue_inputs'] = [['exchange_dataset_id' => $unclassified->id, 'coverage' => 'National', 'reason' => 'Observed revenue with missing classification.']];
    expect(fn () => app(ShaAccountService::class)->assembleFromExchange($this->actor, $attributes))
        ->toThrow(ValidationException::class);
});

test('revenue from a different scope or currency cannot enter the selected round', function () {
    [$round, $expenditure] = nhaJourney($this->actor, nhaRows());
    $differentPeriod = nhaRevenueDataset($this->actor, [[...nhaRevenueRow(), 'period' => '2023']]);
    $attributes = [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $expenditure->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'The version records current expenditure in the selected period.',
        'revenue_inputs' => [['exchange_dataset_id' => $differentPeriod->id, 'coverage' => 'Prior year', 'reason' => 'Observed scheme revenue in another year.']],
    ];
    expect(fn () => app(ShaAccountService::class)->assembleFromExchange($this->actor, $attributes))
        ->toThrow(ValidationException::class);

    $differentCurrency = nhaRevenueDataset($this->actor, [nhaRevenueRow()]);
    $usdFields = array_map(fn (array $field): array => $field['name'] === 'value' ? [...$field, 'currency' => 'USD'] : $field, $differentCurrency->metadata['fields']);
    $usd = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'usd-revenue',
        'metadata' => [...$differentCurrency->metadata, 'fields' => $usdFields], 'records' => $differentCurrency->records,
    ]);
    $attributes['revenue_inputs'][0]['exchange_dataset_id'] = $usd->id;
    expect(fn () => app(ShaAccountService::class)->assembleFromExchange($this->actor, $attributes))
        ->toThrow(ValidationException::class);
});

test('revenue classifications respect the accounting round depth limit', function () {
    $period = ReportingPeriod::query()->firstOrCreate(
        ['country_code' => $this->actor->country_code, 'label' => '2024'],
        ['period_id' => (string) str()->uuid(), 'period_type' => 'calendar_year', 'starts_on' => '2024-01-01', 'ends_on' => '2024-12-31', 'is_active' => true],
    );
    $rounds = app(AccountingRoundService::class);
    $round = $rounds->create($this->actor, [
        'name' => 'NHA 2024', 'purpose' => 'Working account', 'analytical_scope' => 'National revenue',
        'methodology_version' => 'SHA 2011', 'reporting_currency' => 'ETB', 'currency_basis' => 'current_local_currency',
    ], [$period->id], IchaClassification::query()->where('verification_status', 'VERIFIED')->orderBy('sort_order')->get()->unique('dimension')->pluck('id')->all(), []);
    $revenue = nhaRevenueDataset($this->actor, [nhaRevenueRow('FS.1.1')]);
    $fs = $round->classifications()->where('dimension', 'FS')->firstOrFail();
    $round->classifications()->updateExistingPivot($fs->id, ['maximum_level' => 1]);
    $rounds->activate($this->actor, $round);
    expect(fn () => app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'period' => '2024', 'geography' => 'national',
        'version' => 'sha-account-v1', 'revenue_inputs' => [
            ['exchange_dataset_id' => $revenue->id, 'coverage' => 'National', 'reason' => 'Revenue classification exceeds round depth.'],
        ],
    ]))->toThrow(ValidationException::class);
});

test('revenue authorization is rechecked for view and denied export', function () {
    [$round, $expenditure] = nhaJourney($this->actor, nhaRows());
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['health_expenditure'], 'periods' => ['2024'], 'geographies' => ['national'],
        'operations' => ['access', 'transformation', 'reuse', 'export'],
    ]);
    $grant->authorizedUsers()->attach($this->actor->id);
    $revenue = nhaRevenueDataset($this->actor, [nhaRevenueRow()], [
        ['grant_id' => $grant->id, 'scope' => ['concept' => 'health_expenditure', 'period' => '2024', 'geography' => 'national']],
    ]);
    $account = app(ShaAccountService::class)->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'exchange_dataset_id' => $expenditure->id,
        'period' => '2024', 'geography' => 'national', 'version' => 'sha-account-v1',
        'source_selection_reason' => 'Expenditure version covers the recorded services.',
        'revenue_inputs' => [['exchange_dataset_id' => $revenue->id, 'coverage' => 'National', 'reason' => 'Observed financing scheme revenue.']],
    ]);
    $this->actingAs($this->actor)->get(route('applications.nha.account.csv', $account))->assertSuccessful();
    $grant->update(['operations' => ['access', 'transformation', 'reuse']]);
    $this->get(route('applications.nha.account.csv', $account))->assertForbidden();
    $this->get(route('applications.nha.account.pdf', $account))->assertForbidden();
    $grant->update(['status' => 'REVOKED']);
    $this->get(route('applications.nha.tables', ['account' => $account->id]))->assertNotFound();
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
            expect($exception->errors())->toHaveKey($case === 'overlap' ? 'evidence_decisions' : 'inputs');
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

test('competing government and partner evidence requires an explicit decision before assembly', function () {
    [$round, $government] = nhaJourney($this->actor, [nhaRows()[0]]);
    $partner = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'partner-actuals', 'version_number' => 3,
        'metadata' => $government->metadata, 'records' => [['data' => [...nhaRows()[0], 'value' => '140.00']]],
    ]);
    $inputs = [
        ['exchange_dataset_id' => $government->id, 'role' => 'Government', 'coverage' => 'Public inpatient',
            'reason' => 'Government actuals for inpatient care.'],
        ['exchange_dataset_id' => $partner->id, 'role' => 'Partner', 'coverage' => 'Partner inpatient',
            'reason' => 'Partner actuals for inpatient care.'],
    ];
    $service = app(ShaAccountService::class);
    $attributes = ['accounting_round_id' => $round->id, 'period' => '2024', 'geography' => 'national',
        'version' => 'sha-account-v1', 'inputs' => $inputs];
    $preview = $service->previewEvidence($this->actor, $inputs, '2024', 'national', 'ETB');
    expect($preview['conflicts'])->toHaveCount(1)
        ->and($preview['conflicts'][0])->toHaveCount(2)
        ->and($preview['total'])->toBeNull();
    expect(fn () => $service->assembleFromExchange($this->actor, $attributes))->toThrow(ValidationException::class);
    $ids = array_column($preview['conflicts'][0], 'id');
    $decision = ['candidates' => $ids, 'weights' => [$ids[0] => '1', $ids[1] => '0'],
        'reason' => 'Government source is authoritative; partner evidence duplicates this expenditure.'];
    expect($service->previewEvidence($this->actor, $inputs, '2024', 'national', 'ETB', [$decision])['total'])->toBe('100.00');
    $account = $service->assembleFromExchange($this->actor, [...$attributes, 'evidence_decisions' => [$decision]]);
    expect($account->rows)->toHaveCount(1)
        ->and($account->rows->first()->value)->toBe('100.00000000')
        ->and($account->rows->first()->lineage['evidence_decision']['method'])->toBe('source_of_record')
        ->and($account->source_lineage[0]['evidence_decisions'][0]['candidates'])->toHaveCount(2)
        ->and($account->reconciliationChecks->last()->details['evidence_decisions'][0]['reason'])->toBe($decision['reason']);
    $this->actingAs($this->actor)->withSession([PersistAccountingRound::SESSION_KEY => $round->id])
        ->get(route('workspace.sha.accounts.view', ['shaView' => 'sha-accounts']))
        ->assertSuccessful()->assertSee('Competing evidence')->assertSee('140.00')
        ->assertSee('partner evidence duplicates this expenditure');
    $this->get(route('workspace.sha.accounts.view', ['shaView' => 'reconciliation-checks']))
        ->assertSuccessful()->assertSee('Resolved competing evidence')
        ->assertSee('partner evidence duplicates this expenditure');
    $this->get(route('applications.nha.dashboard', ['account' => $account->id]))
        ->assertSuccessful()->assertSee('100.00 ETB');

    $second = $service->assembleFromExchange($this->actor, [...$attributes, 'version' => 'sha-account-v2',
        'evidence_decisions' => [[...$decision, 'weights' => [$ids[0] => '0.25', $ids[1] => '0.75'],
            'reason' => 'Allocate the two competing estimates by validated population share.']]]);
    expect($service->previewEvidence($this->actor, $inputs, '2024', 'national', 'ETB',
        [[...$decision, 'weights' => [$ids[0] => '0.25', $ids[1] => '0.75'],
            'reason' => 'Allocate the two competing estimates by validated population share.']])['total'])->toBe('130.00');
    expect($second->rows->pluck('value')->all())->toBe(['25.00000000', '105.00000000'])
        ->and($account->fresh()->rows->pluck('value')->all())->toBe(['100.00000000'])
        ->and($second->source_lineage[0]['evidence_decisions'][0]['method'])->toBe('weighted_allocation');
    $this->get(route('applications.nha.dashboard', ['account' => $second->id]))
        ->assertSuccessful()->assertSee('130.00 ETB');
});

test('invalid evidence allocations and incomplete candidates fail closed', function () {
    [$round, $first] = nhaJourney($this->actor, [nhaRows()[0]]);
    $second = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'partner', 'version_number' => 1,
        'metadata' => $first->metadata, 'records' => [['data' => nhaRows()[0]]],
    ]);
    $inputs = [
        ['exchange_dataset_id' => $first->id, 'role' => 'Government', 'coverage' => 'Public inpatient', 'reason' => 'Government inpatient expenditure.'],
        ['exchange_dataset_id' => $second->id, 'role' => 'Partner', 'coverage' => 'Partner inpatient', 'reason' => 'Partner inpatient expenditure.'],
    ];
    $attributes = ['accounting_round_id' => $round->id, 'period' => '2024', 'geography' => 'national',
        'version' => 'sha-account-v1', 'inputs' => $inputs];
    $ids = [$first->id.':1', $second->id.':1'];
    foreach ([[$ids[0] => '1', $ids[1] => '1'], [$ids[0] => '0.5'], [$ids[0] => '-0.1', $ids[1] => '1.1']] as $weights) {
        expect(fn () => app(ShaAccountService::class)->previewEvidence($this->actor, $inputs, '2024', 'national', 'ETB',
            [['candidates' => $ids, 'weights' => $weights,
                'reason' => 'Review of competing government and partner sources.']]))->toThrow(ValidationException::class);
        expect(fn () => app(ShaAccountService::class)->assembleFromExchange($this->actor, [...$attributes,
            'evidence_decisions' => [['candidates' => $ids, 'weights' => $weights,
                'reason' => 'Review of competing government and partner sources.']]]))->toThrow(ValidationException::class);
    }
    expect(fn () => app(ShaAccountService::class)->assembleFromExchange($this->actor, [...$attributes,
        'evidence_decisions' => [['candidates' => [$ids[0], '999:1'], 'weights' => [$ids[0] => '1', '999:1' => '0'],
            'reason' => 'Incorrect candidate list for competing sources.']]]))->toThrow(ValidationException::class);
});

test('withdrawn competing evidence cannot be previewed or used in a resolution', function () {
    [$round, $first, $grant] = nhaJourney($this->actor, [nhaRows()[0]], restricted: true);
    $second = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'partner', 'version_number' => 1,
        'metadata' => $first->metadata, 'records' => [['data' => nhaRows()[0]]],
    ]);
    $inputs = [
        ['exchange_dataset_id' => $first->id, 'role' => 'Government', 'coverage' => 'Government',
            'reason' => 'Government expenditure is authoritative.'],
        ['exchange_dataset_id' => $second->id, 'role' => 'Partner', 'coverage' => 'Partner',
            'reason' => 'Partner expenditure requires reconciliation.'],
    ];
    $grant->update(['status' => 'REVOKED']);
    $service = app(ShaAccountService::class);
    expect(fn () => $service->previewEvidence($this->actor, $inputs, '2024', 'national', 'ETB'))->toThrow(HttpException::class);
    expect(fn () => $service->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'period' => '2024', 'geography' => 'national',
        'version' => 'sha-account-v1', 'inputs' => $inputs,
        'evidence_decisions' => [['candidates' => [$first->id.':1', $second->id.':1'],
            'weights' => [$first->id.':1' => '0', $second->id.':1' => '1'],
            'reason' => 'Partner evidence replaces withdrawn government evidence.']],
    ]))->toThrow(HttpException::class);
});

test('a parent aggregate can be replaced by distinct child scopes without discarding either child', function () {
    [$round, $parent] = nhaJourney($this->actor, [[...nhaRows()[0], 'HC' => 'HC.1', 'value' => '300.00']]);
    $children = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'disaggregated', 'version_number' => 2,
        'metadata' => $parent->metadata, 'records' => [
            ['data' => [...nhaRows()[0], 'value' => '100.00']],
            ['data' => [...nhaRows()[0], 'HC' => 'HC.1.2', 'value' => '150.00']],
        ],
    ]);
    $inputs = [
        ['exchange_dataset_id' => $parent->id, 'role' => 'Aggregate', 'coverage' => 'All curative care',
            'reason' => 'Aggregate estimate before disaggregation.'],
        ['exchange_dataset_id' => $children->id, 'role' => 'Disaggregated', 'coverage' => 'Disjoint curative categories',
            'reason' => 'Child expenditure scopes are separately measured.'],
    ];
    $service = app(ShaAccountService::class);
    $conflict = $service->previewEvidence($this->actor, $inputs, '2024', 'national', 'ETB')['conflicts'][0];
    expect($conflict)->toHaveCount(3);
    $ids = array_column($conflict, 'id');
    $decision = ['candidates' => $ids, 'weights' => [$ids[0] => '0', $ids[1] => '1', $ids[2] => '1'],
        'reason' => 'Replace the aggregate with distinct measured inpatient and day care.'];
    expect($service->previewEvidence($this->actor, $inputs, '2024', 'national', 'ETB', [$decision])['total'])->toBe('250.00');
    $account = $service->assembleFromExchange($this->actor, [
        'accounting_round_id' => $round->id, 'period' => '2024', 'geography' => 'national',
        'version' => 'sha-account-v1', 'inputs' => $inputs, 'evidence_decisions' => [$decision],
    ]);
    expect($account->rows->pluck('value')->all())->toBe(['100.00000000', '150.00000000'])
        ->and($account->source_lineage[0]['evidence_decisions'][0]['method'])->toBe('disaggregated_selection');
});

test('analysts inspect competing evidence and refresh a validated total before assembly', function () {
    [$round, $first] = nhaJourney($this->actor, [nhaRows()[0]]);
    $second = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'partner-estimate', 'version_number' => 1,
        'metadata' => $first->metadata, 'records' => [['data' => [...nhaRows()[0], 'value' => '140.00']]],
    ]);
    $this->withSession([PersistAccountingRound::SESSION_KEY => $round->id]);
    $component = Livewire::actingAs($this->actor)->test('pages::health-accounts.accounts.index')
        ->set('view', 'create')
        ->set('period', '2024')
        ->set('geography', 'national')
        ->set('exchangeDatasetId', (string) $first->id)
        ->set('sourceSelectionReason', 'Government expenditure requires comparison.')
        ->set('additionalInputs', [[
            'exchange_dataset_id' => (string) $second->id, 'role' => 'Partner',
            'coverage' => 'Partner inpatient', 'reason' => 'Partner expenditure needs review.',
        ]])
        ->call('inspectEvidence')
        ->assertHasNoErrors()
        ->assertSee('Overlap 1')
        ->assertSee('140.00');
    $decisions = $component->get('evidenceDecisions');
    $ids = $decisions[0]['candidates'];
    $component->set('evidenceDecisions.0.weights.'.$ids[0], '1')
        ->set('evidenceDecisions.0.weights.'.$ids[1], '0')
        ->set('evidenceDecisions.0.reason', 'Government actuals supersede the duplicate partner estimate.')
        ->call('estimateEvidence')
        ->assertHasNoErrors()
        ->assertSee('Provisional account total:')
        ->assertSee('100.00 ETB');
    $component->set('evidenceDecisions.0.weights.'.$ids[0], '0.5')
        ->assertSet('evidenceTotal', null)
        ->call('estimateEvidence')
        ->assertHasErrors(['evidence_decisions'])
        ->assertDontSee('Provisional account total:');
});

test('preview rejects duplicate versions and modeled rows before displaying any total', function () {
    [, $dataset] = nhaJourney($this->actor, [nhaRows()[0]]);
    $service = app(ShaAccountService::class);
    $selection = ['exchange_dataset_id' => $dataset->id, 'coverage' => 'Inpatient'];
    expect(fn () => $service->previewEvidence($this->actor, [$selection, $selection], '2024', 'national', 'ETB'))
        ->toThrow(ValidationException::class);

    $modeled = ExchangeDataset::create([
        'country_code' => $this->actor->country_code, 'output_name' => 'modeled-row', 'version_number' => 1,
        'metadata' => $dataset->metadata,
        'records' => [['data' => [...nhaRows()[0], 'value_type' => 'MODELED']]],
    ]);
    expect(fn () => $service->previewEvidence($this->actor,
        [['exchange_dataset_id' => $modeled->id, 'coverage' => 'Inpatient']], '2024', 'national', 'ETB'))
        ->toThrow(ValidationException::class);
});
