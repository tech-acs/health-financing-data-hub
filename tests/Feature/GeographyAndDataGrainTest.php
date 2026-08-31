<?php

use App\Models\DataSource;
use App\Models\Geography;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceOwner;
use App\Models\User;
use App\Services\SourceAuthorizationGrantService;
use Livewire\Livewire;

test('catalogues are seeded and scoped to the configured country', function () {
    expect(Geography::query()->where('code', 'national')->value('name'))->toBe('Ethiopia')
        ->and(Geography::query()->where('country_code', 'KEN')->count())->toBe(0);

    $administrator = User::factory()->instanceAdministrator()->create();
    $this->actingAs($administrator)->get('/administration/geographies')->assertSuccessful()->assertSee('Geographies');
    $this->actingAs($administrator)->get('/administration/geographies')->assertSee('flex items-center justify-end gap-2', false);
    $this->actingAs(User::factory()->create())->get('/administration/geographies')->assertForbidden();
});

test('an administrator can create, archive, and reactivate a geography', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $national = Geography::query()->where('code', 'national')->firstOrFail();

    Livewire::actingAs($administrator)->test('pages::administration.geographies.index')
        ->set('name', 'Amhara')->set('level', 'region')->set('parentId', $national->id)
        ->assertSet('code', 'amhara')->call('saveGeography')->assertRedirect('/administration/geographies?saved=1');
    $region = Geography::query()->where('code', 'amhara')->firstOrFail();
    Livewire::actingAs($administrator)->test('pages::administration.geographies.index')->call('archiveGeography', $region->id)->assertRedirect('/administration/geographies?archived=1');
    Livewire::actingAs($administrator)->test('pages::administration.geographies.index')->call('reactivateGeography', $region->id)->assertRedirect('/administration/geographies?reactivated=1');

});

test('active geography children block archiving and archived parents block reactivation', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $national = Geography::query()->where('code', 'national')->firstOrFail();
    $region = Geography::factory()->create(['code' => 'test_region', 'level' => 'region', 'parent_id' => $national->id]);
    $woreda = Geography::factory()->create(['code' => 'test_woreda', 'level' => 'woreda', 'parent_id' => $region->id]);

    Livewire::actingAs($administrator)->test('pages::administration.geographies.index')->call('archiveGeography', $region->id)->assertHasErrors('archive');
    $region->update(['is_active' => false]);
    Livewire::actingAs($administrator)->test('pages::administration.geographies.index')->call('reactivateGeography', $woreda->id)->assertHasErrors('archive');
});

test('grant creation exposes only active catalogue selectors', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $this->actingAs($administrator)->get('/administration/authorization-grants/create')
        ->assertSuccessful()
        ->assertSee('Select active places from the geography catalogue.')
        ->assertDontSee('Type a geography and press Enter.');

});

test('grant service accepts active geography codes', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $owner = SourceOwner::factory()->create();
    $dataSource = DataSource::factory()->create(['source_owner_id' => $owner->id]);
    $grant = app(SourceAuthorizationGrantService::class)->create($administrator, [
        'data_source_id' => $dataSource->id, 'name' => 'Archived scope',
        'concepts' => ['total_health_expenditure'], 'periods' => ['FY 2024/25'],
        'geographies' => ['national'], 'operations' => ['access'],
        'authorized_user_ids' => [$administrator->id], 'data_usage_terms' => 'Retain for seven years.',
        'effective_from' => '2024-01-01',
    ]);

    expect($grant)->toBeInstanceOf(SourceAuthorizationGrant::class);
});
