<?php

use App\Models\ExchangeDataset;
use App\Models\ReportingPeriod;
use App\Models\SourceAuthorizationGrant;
use App\Models\User;
use App\Services\Warehouse\WarehouseCollectionService;
use Database\Seeders\IchaCodeListSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function inventoryDataset(string $name, array $rows, array $metadata = []): ExchangeDataset
{
    return ExchangeDataset::create([
        'country_code' => config('health_financing.instance.country_code'),
        'version_number' => 2,
        'output_name' => 'table',
        'records' => array_map(fn (array $row): array => ['data' => $row], $rows),
        'metadata' => [
            'name' => $name, 'coverage' => '2024', 'quality' => ['status' => 'PASSED'],
            'fields' => array_map(fn (string $field): array => ['name' => $field, 'meaning' => $field], array_keys($rows[0] ?? [])),
            'access_conditions' => [], ...$metadata,
        ],
    ]);
}

test('dashboard tables and inventory offer configured reporting years while allowing unregistered years', function () {
    $analyst = User::factory()->administrator()->create();
    foreach ([['2024', true], ['2022', true], ['2023', false]] as [$label, $active]) {
        ReportingPeriod::query()->create([
            'period_id' => (string) str()->uuid(), 'country_code' => $analyst->country_code,
            'label' => $label, 'period_type' => 'calendar_year',
            'starts_on' => "{$label}-01-01", 'ends_on' => "{$label}-12-31", 'is_active' => $active,
        ]);
    }
    ReportingPeriod::query()->create([
        'period_id' => (string) str()->uuid(), 'country_code' => 'ZZZ',
        'label' => '2025', 'period_type' => 'calendar_year',
        'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'is_active' => true,
    ]);

    foreach (['applications.nha.dashboard', 'applications.nha.tables'] as $route) {
        $this->actingAs($analyst)->get(route($route))
            ->assertSuccessful()->assertSee('id="nha-inventory-year"', false)
            ->assertSee('value="2024"', false)->assertSee('value="2022"', false)
            ->assertSee('Other year…')->assertDontSee('value="2023"', false)
            ->assertDontSee('value="2025"', false);
    }

    $this->get(route('applications.nha.inventory', ['year' => '2024']))
        ->assertSuccessful()->assertSee('id="year"', false)->assertSee('value="2024" selected', false);
    $this->get(route('applications.nha.inventory', ['year' => '2021']))
        ->assertSuccessful()->assertSee('value="other" selected', false)
        ->assertSee('id="other-year"', false)->assertSee('value="2021"', false)
        ->assertSee('No accessible evidence for 2021');
});

test('an analyst can inspect exact lake and admitted warehouse versions for a country year without an accounting round', function () {
    Storage::fake(config('filesystems.default'));
    $analyst = User::factory()->administrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'reuse'],
    ]);
    $grant->authorizedUsers()->attach($analyst);
    $lake = app(WarehouseCollectionService::class)->collect($analyst, [
        'grant_id' => $grant->id, 'series_name' => 'IFMIS actuals', 'coverage' => '2024',
        'concept' => 'budget', 'period' => '2024', 'geography' => 'national',
        'provenance_uri' => 'https://example.test/actuals',
    ], UploadedFile::fake()->createWithContent('actuals.csv', "amount,programme\n10,clinic"));
    $dataset = inventoryDataset('Government actual expenditure', [
        ['period' => '2024', 'value' => '10', 'expenditure_type' => 'CURRENT', 'HC' => 'HC.1.1', 'HC_version' => '2011', 'HF' => 'HF.1', 'HF_version' => '2011'],
    ], ['nha_evidence_type' => 'ACTUAL_EXPENDITURE', 'nha_source_family' => 'government_actuals',
        'fields' => [
            ['name' => 'period', 'meaning' => 'reporting period'],
            ['name' => 'value', 'meaning' => 'health expenditure amount'],
            ['name' => 'expenditure_type', 'meaning' => 'SHA expenditure type'],
            ['name' => 'HC', 'meaning' => 'SHA 2011 health care function'],
            ['name' => 'HC_version', 'meaning' => 'SHA classification version'],
            ['name' => 'HF', 'meaning' => 'SHA 2011 health care financing scheme'],
            ['name' => 'HF_version', 'meaning' => 'SHA classification version'],
            ['name' => 'programme', 'meaning' => 'source programme identifier'],
        ],
        'provenance' => ['inputs' => ['input' => ['source' => 'lake', 'version_id' => $lake->id]]]]);

    $this->actingAs($analyst)->get(route('applications.nha.inventory', ['year' => '2024']))
        ->assertSuccessful()->assertSee('IFMIS actuals')->assertSee('Government actual expenditure')
        ->assertSee('warehouse #'.$dataset->id)->assertSee('lake #'.$lake->id)
        ->assertSee('programme')->assertSee('Actual expenditure')->assertSee('2024')
        ->assertSee('Partial')->assertSee('Coverage is not confirmed complete')
        ->assertSee('Household expenditure surveys');
});

test('restricted versions and their lineage never appear in another users inventory', function () {
    Storage::fake(config('filesystems.default'));
    $owner = User::factory()->administrator()->create();
    $other = User::factory()->create();
    $other->givePermissionTo('view:exchange-datasets');
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'],
        'geographies' => ['national'], 'operations' => ['staging', 'access', 'reuse'],
    ]);
    $grant->authorizedUsers()->attach($owner);
    $lake = app(WarehouseCollectionService::class)->collect($owner, [
        'grant_id' => $grant->id, 'series_name' => 'Secret source system', 'coverage' => '2024',
        'concept' => 'budget', 'period' => '2024', 'geography' => 'national',
        'provenance_uri' => 'https://example.test/private',
    ], UploadedFile::fake()->createWithContent('private.csv', "amount\n99"));
    inventoryDataset('Restricted secret', [['period' => '2024', 'value' => 'very-private-amount']], [
        'access_conditions' => [['grant_id' => $grant->id, 'scope' => ['concept' => 'budget', 'period' => '2024', 'geography' => 'national'], 'terms' => 'Private terms']],
        'provenance' => ['inputs' => ['input' => ['source' => 'lake', 'version_id' => $lake->id]]],
    ]);
    inventoryDataset('Visible allocation', [['period' => '2024', 'value' => '10']], ['nha_evidence_type' => 'BUDGET_ALLOCATION']);

    $this->actingAs($other)->get(route('applications.nha.inventory', ['year' => '2024']))
        ->assertSuccessful()->assertSee('Visible allocation')->assertSee('Budget allocation')
        ->assertDontSee('Restricted secret')->assertDontSee('Private terms')->assertDontSee('Secret source system')
        ->assertDontSee('very-private-amount');
    $this->actingAs($owner)->get(route('applications.nha.inventory', ['year' => '2024']))
        ->assertSuccessful()->assertSee('Restricted secret')->assertSee('Private terms');
    $grant->update(['operations' => ['staging', 'access']]);
    $this->get(route('applications.nha.inventory', ['year' => '2024']))
        ->assertSuccessful()->assertDontSee('Restricted secret')->assertDontSee('Private terms');
});

test('incomplete classification and revenue evidence cannot be presented as complete expenditure tables', function () {
    $analyst = User::factory()->administrator()->create();
    inventoryDataset('Incomplete expenditure', [
        ['period' => '2024', 'value' => '10', 'expenditure_type' => 'CURRENT', 'HC' => 'HC.1', 'HC_version' => '2011', 'HF' => 'HF.1', 'HF_version' => '2011'],
        ['period' => '2024', 'value' => '5', 'expenditure_type' => 'CURRENT', 'HC' => '', 'HC_version' => '2011', 'HF' => 'HF.2', 'HF_version' => '2011'],
    ], ['nha_evidence_type' => 'ACTUAL_EXPENDITURE', 'nha_coverage_status' => 'COMPLETE']);
    inventoryDataset('Insurer revenues', [
        ['period' => '2024', 'value' => '12', 'FS' => 'FS.1', 'FS_version' => '2011', 'HF' => 'HF.1', 'HF_version' => '2011'],
    ], ['nha_evidence_type' => 'FINANCING_REVENUE', 'nha_coverage_status' => 'COMPLETE',
        'fields' => [
            ['name' => 'period', 'meaning' => 'reporting period'],
            ['name' => 'value', 'meaning' => 'financing scheme revenue'],
            ['name' => 'FS', 'meaning' => 'SHA 2011 source of financing'],
            ['name' => 'FS_version', 'meaning' => 'SHA classification version'],
            ['name' => 'HF', 'meaning' => 'SHA 2011 health care financing scheme'],
            ['name' => 'HF_version', 'meaning' => 'SHA classification version'],
        ],
    ]);

    $this->actingAs($analyst)->get(route('applications.nha.inventory', ['year' => '2024']))
        ->assertSuccessful()->assertSee('Financing revenues')->assertSee('Unclassified HC values')
        ->assertSee('Current expenditure by HC')->assertSee('FS × HF financing revenues')
        ->assertSee('Unavailable')->assertDontSee('0.00');
});

test('even verified classification and declared coverage cannot establish national CHE from one dataset', function () {
    $this->seed(IchaCodeListSeeder::class);
    $analyst = User::factory()->administrator()->create();
    inventoryDataset('Classified actuals', [
        ['period' => '2024', 'geography' => 'national', 'currency' => 'ETB', 'value' => '0', 'expenditure_type' => 'CURRENT', 'HC' => 'HC.1.1', 'HC_version' => 'SHA-2011'],
    ], [
        'nha_coverage_status' => 'COMPLETE',
        'fields' => [
            ['name' => 'period', 'meaning' => 'reporting period'],
            ['name' => 'geography', 'meaning' => 'reporting geography'],
            ['name' => 'currency', 'meaning' => 'currency'],
            ['name' => 'value', 'meaning' => 'health expenditure amount'],
            ['name' => 'expenditure_type', 'meaning' => 'SHA expenditure type'],
            ['name' => 'HC', 'meaning' => 'SHA 2011 health care function'],
            ['name' => 'HC_version', 'meaning' => 'SHA classification version'],
        ],
    ]);

    $this->actingAs($analyst)->get(route('applications.nha.inventory', ['year' => '2024']))
        ->assertSuccessful()->assertSeeInOrder(['Current expenditure by HC', 'Partial'])
        ->assertSeeInOrder(['HF × HP current expenditure', 'Unavailable'])
        ->assertSee('Coverage is not confirmed complete as national CHE');
});

test('an empty year shows seven unavailable tables and explicit source gaps', function () {
    $analyst = User::factory()->administrator()->create();
    inventoryDataset('Other year', [['period' => '2023', 'value' => '1']], ['coverage' => '2023']);

    $this->actingAs($analyst)->get(route('applications.nha.inventory', ['year' => '2024']))
        ->assertSuccessful()->assertSee('No accessible evidence for 2024')
        ->assertSee('No eligible actual expenditure evidence')
        ->assertSee('Existing NHA or HAPT records');
    $this->get(route('applications.nha.inventory', ['year' => 'nope']))->assertSessionHasErrors('year');
    $this->get(route('applications.nha.inventory'))->assertSessionHasErrors('year');
    $this->get(route('applications.nha.inventory', ['year' => '2024']))->assertSuccessful();
    $this->get(route('applications.nha.inventory', ['year' => '2024']))->assertSee('Unavailable');
    $this->get(route('applications.nha.inventory', ['year' => '2024']))->assertDontSee('Other year · warehouse #');
    $this->get(route('applications.nha.inventory', ['year' => '2024']))->assertSee('Seven proposed SHA 2011 tables');
});

test('inventory requires an authenticated viewer with warehouse access', function () {
    $url = route('applications.nha.inventory', ['year' => '2024']);
    $this->get($url)->assertRedirect();
    $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
});

test('a lake edition with a year outside its authorized period is not inventoried for that year', function () {
    Storage::fake(config('filesystems.default'));
    $analyst = User::factory()->administrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'],
        'geographies' => ['national'], 'operations' => ['staging', 'access'],
    ]);
    $grant->authorizedUsers()->attach($analyst);
    app(WarehouseCollectionService::class)->collect($analyst, [
        'grant_id' => $grant->id, 'series_name' => 'Different reporting period',
        'coverage' => '2025', 'concept' => 'budget', 'period' => '2024',
        'geography' => 'national', 'provenance_uri' => 'https://example.test/mismatch',
    ], UploadedFile::fake()->createWithContent('year.csv', "amount\n10"));

    $this->actingAs($analyst)->get(route('applications.nha.inventory', ['year' => '2025']))
        ->assertSuccessful()->assertDontSee('Different reporting period');
});
