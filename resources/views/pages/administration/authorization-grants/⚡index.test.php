<?php

use App\Models\User;
use Livewire\Livewire;

it('renders the source authorization grants page SFC for an administrator', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::administration.authorization-grants.index')
        ->assertStatus(200)
        ->assertDontSee('Register data provider')
        ->assertSee('Grant register');
});

it('mounts the source authorization route as the page SFC', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    $this->actingAs($administrator)
        ->get(route('administration.authorization-grants'))
        ->assertSuccessful()
        ->assertSee('Source authorization grants');
});
