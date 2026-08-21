<?php

use App\Models\User;
use Livewire\Livewire;

it('renders the role management SFC for an instance administrator', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.index')
        ->assertStatus(200)
        ->assertSee('Assign application role')
        ->assertSee('Current role assignments');
});

it('mounts role management through the role assignment page', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    $this->actingAs($administrator)
        ->get(route('administration.roles.assign'))
        ->assertSuccessful()
        ->assertSee('Assign application role');
});
