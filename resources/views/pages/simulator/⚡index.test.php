<?php

use App\Models\User;
use Livewire\Livewire;

it('renders the simulator page SFC for an authorized user', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('view simulator');

    Livewire::actingAs($user)
        ->test('pages::simulator.index')
        ->assertStatus(200)
        ->assertSee('Scenario workspace')
        ->assertSee('Approved baselines')
        ->assertSee('Pin a scenario run');
});

it('preserves simulator URL state in the SFC', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('view simulator');

    Livewire::withQueryParams(['q' => 'run-filter', 'status' => 'QUEUED'])
        ->actingAs($user)
        ->test('pages::simulator.index')
        ->assertSet('search', 'run-filter')
        ->assertSet('statusFilter', 'QUEUED')
        ->set('view', 'runs')
        ->assertSee('Scenario runs');
});

it('mounts the simulator route view parameter in the SFC', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('view simulator');

    $this->actingAs($user)
        ->get(route('workspace.simulator.view', ['simulatorView' => 'runs']))
        ->assertSuccessful()
        ->assertSee('Scenario runs');
});
