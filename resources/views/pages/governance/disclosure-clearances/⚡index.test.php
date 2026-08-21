<?php

use App\Models\User;
use Livewire\Livewire;

it('renders the disclosure clearances page SFC for an authorized reviewer', function () {
    $reviewer = User::factory()->instanceAdministrator()->create();

    Livewire::actingAs($reviewer)
        ->test('pages::governance.disclosure-clearances.index')
        ->assertStatus(200)
        ->assertSee('Disclosure clearances')
        ->assertSee('Restricted outputs awaiting review')
        ->assertSee('Clearance history');
});

it('mounts the disclosure clearances route as the page SFC', function () {
    $reviewer = User::factory()->instanceAdministrator()->create();

    $this->actingAs($reviewer)
        ->get(route('workspace.governance.disclosure-clearances'))
        ->assertSuccessful()
        ->assertSee('Disclosure clearances');
});
