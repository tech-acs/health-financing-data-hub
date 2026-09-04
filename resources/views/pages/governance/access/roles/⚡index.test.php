<?php

use App\Models\User;
use Livewire\Livewire;

it('renders the role management SFC for an administrator', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.index')
        ->assertStatus(200)
        ->assertSee('Assign application role')
        ->assertDontSee('Current role assignments');
});

it('mounts role management through the role assignment page', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)
        ->get(route('administration.roles.assign'))
        ->assertSuccessful()
        ->assertSee('Assign application role');
});

it('uses a responsive masonry layout for permission groups', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)
        ->get(route('administration.roles.create'))
        ->assertSuccessful()
        ->assertSee('columns-1 gap-4 md:columns-2 xl:columns-3', false)
        ->assertSee('break-inside-avoid', false);
});

it('supports selecting all permissions within a group and reports the group count', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.catalogue')
        ->set('view', 'create')
        ->assertSee('Select all')
        ->assertSee('wire:model.live="selectedPermissions"', false)
        ->assertSee('0 of 13 selected')
        ->call('togglePermissionGroup', 'Manage')
        ->assertSet('selectedPermissions', fn (array $permissions): bool => count($permissions) === 13)
        ->assertSee('13 of 13 selected')
        ->call('togglePermissionGroup', 'Manage')
        ->assertSet('selectedPermissions', []);
});
