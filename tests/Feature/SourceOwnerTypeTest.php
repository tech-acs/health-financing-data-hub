<?php

use App\Models\SourceOwner;
use App\Models\SourceOwnerType;
use App\Models\User;
use Livewire\Livewire;

test('provider type management lists seeded types', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    $this->actingAs($administrator)
        ->get('/administration/data-provider-types')
        ->assertSuccessful()
        ->assertSee('Government ministry')
        ->assertSee('Government agency')
        ->assertSee('Development partner')
        ->assertSee('External reference');
});

test('an administrator can create and archive a provider type', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::administration.data-provider-types.index')
        ->set('code', 'research_institute')
        ->set('name', 'Research institute')
        ->set('description', 'An independent research organization.')
        ->set('sortOrder', 50)
        ->call('saveType')
        ->assertRedirect('/administration/data-provider-types?saved=1');

    $type = SourceOwnerType::query()->where('code', 'research_institute')->firstOrFail();

    Livewire::actingAs($administrator)
        ->test('pages::administration.data-provider-types.index')
        ->call('archiveType', $type->id)
        ->assertRedirect('/administration/data-provider-types?archived=1');

    expect($type->fresh()->is_active)->toBeFalse();
});

test('archived provider types remain linked to existing providers', function () {
    $type = SourceOwnerType::factory()->create(['is_active' => false]);
    $owner = SourceOwner::factory()->create(['source_owner_type_id' => $type->id]);

    expect($owner->fresh()->type->is($type))->toBeTrue();
});
