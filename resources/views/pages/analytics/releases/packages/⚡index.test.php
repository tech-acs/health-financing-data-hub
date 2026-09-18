<?php

use App\Models\User;
use Livewire\Livewire;

it('renders the release packages page SFC for an authorized steward', function () {
    $steward = User::factory()->administrator()->create();

    Livewire::actingAs($steward)
        ->test('pages::analytics.releases.packages.index')
        ->assertStatus(200)
        ->assertSee('Statistical release packages')
        ->assertSee('Package register')
        ->assertSee('Current')
        ->assertDontSee('Governance reason');
});

it('mounts a release package route view as the page SFC', function () {
    $steward = User::factory()->administrator()->create();
    $round = testActiveAccountingRound($steward, 'Release package route round');

    $this->actingAs($steward)
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get(route('workspace.releases.view', ['releaseView' => 'catalogue']))
        ->assertSuccessful()
        ->assertSee('Statistical release packages');
});
