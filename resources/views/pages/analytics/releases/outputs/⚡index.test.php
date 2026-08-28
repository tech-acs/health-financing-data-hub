<?php

use App\Models\User;
use Livewire\Livewire;

it('renders the release outputs page SFC for an authorized user', function () {
    $user = User::factory()->instanceAdministrator()->create();

    Livewire::actingAs($user)
        ->test('pages::analytics.releases.outputs.index')
        ->assertStatus(200)
        ->assertSee('Release outputs')
        ->assertSee('release-output-tab-working', false)
        ->assertSee('aria-selected="true"', false);
});

it('mounts the release output route view as the page SFC', function () {
    $user = User::factory()->instanceAdministrator()->create();

    $this->actingAs($user)
        ->get(route('workspace.release-outputs.view', ['releaseOutputView' => 'history']))
        ->assertSuccessful()
        ->assertSee('Release outputs')
        ->assertSee('Release history');
});
