<?php

use App\Models\User;
use App\Models\StatisticalReleasePackage;
use Livewire\Livewire;

it('renders the release package outputs page SFC for an authorized user', function () {
    $user = User::factory()->administrator()->create();
    $package = StatisticalReleasePackage::factory()->create();

    Livewire::actingAs($user)
        ->test('pages::analytics.releases.outputs.index', ['package' => $package])
        ->assertStatus(200)
        ->assertSee('Release package outputs')
        ->assertSee('SHA accounts')
        ->assertSee('Indicators');
});

it('mounts the release package output route as the page SFC', function () {
    $user = User::factory()->administrator()->create();
    $round = testActiveAccountingRound($user, 'Release output route round');
    $package = StatisticalReleasePackage::factory()->create(['accounting_round_id' => $round->id, 'version' => 'release-route-test']);

    $this->actingAs($user)
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get(route('workspace.release-outputs.package', ['package' => $package]))
        ->assertSuccessful()
        ->assertSee('Release package outputs')
        ->assertSee('release-route-test')
        ->assertSee('>Release packages</a>', false)
        ->assertSee('sidebar-submenu-link-active bg-surface-muted font-semibold text-foreground', false);
});
