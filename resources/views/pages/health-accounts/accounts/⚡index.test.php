<?php

use App\Models\User;
use Livewire\Livewire;

it('renders the SHA accounts page SFC for an authorized analyst', function () {
    $analyst = User::factory()->administrator()->create();
    $round = testActiveAccountingRound($analyst, 'SHA account SFC round');
    $this->withSession(['health_financing.accounting_round_id' => $round->id]);

    Livewire::actingAs($analyst)
        ->test('pages::health-accounts.accounts.index')
        ->assertStatus(200)
        ->assertSee('SHA accounts')
        ->assertSee('Add account');
});

it('mounts a statistical accounts submenu route as the page SFC', function () {
    $analyst = User::factory()->administrator()->create();
    $round = testActiveAccountingRound($analyst, 'SHA account route round');

    $this->actingAs($analyst)
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get(route('workspace.sha.accounts.view', ['shaView' => 'reconciliation-checks']))
        ->assertSuccessful()
        ->assertSee('Reconciliation checks')
        ->assertSee('Reconciliation check register')
        ->assertDontSee('Account register');

    foreach (['account-releases' => 'Account releases', 'balancing-adjustments' => 'Balancing adjustments'] as $view => $title) {
        $this->actingAs($analyst)
            ->withSession(['health_financing.accounting_round_id' => $round->id])
            ->get(route('workspace.sha.accounts.view', ['shaView' => $view]))
            ->assertSuccessful()
            ->assertSee($title)
            ->assertDontSee('Account register');
    }

    $this->actingAs($analyst)
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get('/workspace/statistical-accounts/methodological-notes')
        ->assertNotFound();
});
