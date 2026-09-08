<?php

use App\Models\DataSource;
use App\Models\SourceOwner;
use App\Models\User;
use App\Services\SourcePayloadParser;
use Livewire\Livewire;

test('the data source register lists sources with their providers', function () {
    $administrator = User::factory()->administrator()->create();
    $source = DataSource::factory()->create(['name' => 'IFMIS source register']);

    $this->actingAs($administrator)
        ->get('/administration/data-sources')
        ->assertSuccessful()
        ->assertSee('IFMIS source register')
        ->assertSee($source->provider->name)
        ->assertSee('Source system register');
});

test('an administrator can register a data source under a provider', function () {
    $administrator = User::factory()->administrator()->create();
    $provider = SourceOwner::factory()->create(['name' => 'Ministry of Finance']);

    Livewire::actingAs($administrator)
        ->test('pages::administration.data-sources.index')
        ->set('providerId', $provider->id)
        ->set('sourceName', 'Test financial system')
        ->set('sourceDescription', 'A test source.')
        ->set('sourceContact', 'sources@example.test')
        ->set('sourceProvenanceUri', 'https://example.test/ifmis-test')
        ->call('createDataSource')
        ->assertRedirect('/administration/data-sources?created=1');

    $source = DataSource::query()->where('name', 'Test financial system')->firstOrFail();

    expect($source->source_owner_id)->toBe($provider->id)
        ->and($source->status)->toBe('ACTIVE')
        ->and($source->code)->toBe('TEST_FINANCIAL_SYSTEM');
});

test('an administrator can edit a provider', function () {
    $administrator = User::factory()->administrator()->create();
    $provider = SourceOwner::factory()->create(['name' => 'Original provider']);

    Livewire::actingAs($administrator)
        ->test('pages::administration.data-providers.index')
        ->call('openEdit', $provider->id)
        ->set('ownerName', 'Updated provider')
        ->set('ownerContact', 'updated@example.test')
        ->call('updateOwner')
        ->assertRedirect('/administration/data-providers?updated=1');

    expect($provider->fresh()->name)->toBe('Updated provider')
        ->and($provider->fresh()->contact)->toBe('updated@example.test');
});

test('provider forms do not request source provenance or authorization evidence', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)
        ->get('/administration/data-providers?modal=create')
        ->assertSuccessful()
        ->assertDontSee('Provenance URI')
        ->assertDontSee('Supporting evidence reference');
});

test('an administrator can edit a data source without changing its stable identity', function () {
    $administrator = User::factory()->administrator()->create();
    $source = DataSource::factory()->create(['code' => 'STABLE_SOURCE', 'name' => 'Original source']);

    Livewire::actingAs($administrator)
        ->test('pages::administration.data-sources.index')
        ->call('openEdit', $source->id)
        ->set('sourceName', 'Updated source')
        ->set('sourceDescription', 'Updated description')
        ->call('updateDataSource')
        ->assertRedirect('/administration/data-sources?updated=1');

    expect($source->fresh()->name)->toBe('Updated source')
        ->and($source->fresh()->description)->toBe('Updated description')
        ->and($source->fresh()->code)->toBe('STABLE_SOURCE');
});

test('generated data source codes are unique within the country', function () {
    $administrator = User::factory()->administrator()->create();
    $source = DataSource::factory()->create(['code' => 'UNIQUE_SOURCE']);

    Livewire::actingAs($administrator)
        ->test('pages::administration.data-sources.index')
        ->set('providerId', $source->source_owner_id)
        ->set('sourceName', 'Duplicate source')
        ->call('createDataSource')
        ->assertHasNoErrors();

    expect(DataSource::query()->where('name', 'Duplicate source')->value('code'))->toBe('DUPLICATE_SOURCE');
});

test('the synthetic DHIS2 expenditure fixture matches the source row contract', function () {
    $payload = file_get_contents(base_path('tests/Fixtures/dhis2/ethiopia-national-expenditures.synthetic.csv'));

    expect($payload)->not->toBeFalse();

    $records = app(SourcePayloadParser::class)->parse($payload, 'CSV', [
        'concepts' => ['health_expenditure'],
        'units' => 'ETB',
        'period' => '2024',
        'geography' => 'ETH',
    ]);

    expect($records)->toHaveCount(5)
        ->and($records[0]['source_code'])->toBe('EXP_SALARY')
        ->and($records[0]['geography'])->toBe('ETH')
        ->and($records[4]['value'])->toBe('355000');
});
