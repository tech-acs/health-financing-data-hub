<?php

use App\Models\User;
use Livewire\Livewire;

it('renders the release packages page SFC for an authorized steward', function () {
    $steward = User::factory()->instanceAdministrator()->create();

    Livewire::actingAs($steward)
        ->test('pages::analytics.releases.packages.index')
        ->assertStatus(200)
        ->assertSee('Statistical release packages')
        ->assertSee('Package register')
        ->assertSee('Current')
        ->assertDontSee('Governance reason');
});

it('mounts a release package route view as the page SFC', function () {
    $steward = User::factory()->instanceAdministrator()->create();

    $this->actingAs($steward)
        ->get(route('workspace.releases.view', ['releaseView' => 'catalogue']))
        ->assertSuccessful()
        ->assertSee('Statistical release packages');
});
