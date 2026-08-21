<?php

use App\Models\User;
use Livewire\Livewire;

it('renders the scorecard page SFC for an authorized user', function () {
    $user = User::factory()->instanceAdministrator()->create();

    Livewire::actingAs($user)
        ->test('pages::analytics.scorecard.index')
        ->assertStatus(200)
        ->assertSee('Release scorecard')
        ->assertSee('scorecard-tab-working', false)
        ->assertSee('aria-selected="true"', false);
});

it('mounts the scorecard route view as the page SFC', function () {
    $user = User::factory()->instanceAdministrator()->create();

    $this->actingAs($user)
        ->get(route('workspace.scorecard.view', ['scorecardView' => 'history']))
        ->assertSuccessful()
        ->assertSee('Release scorecard')
        ->assertSee('Release history');
});
