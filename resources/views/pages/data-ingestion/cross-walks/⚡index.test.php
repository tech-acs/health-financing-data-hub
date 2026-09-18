<?php

use App\Models\User;
use Livewire\Livewire;

it('renders the cross-walk page SFC for an authorized reviewer', function () {
    $reviewer = User::factory()->administrator()->create();

    Livewire::actingAs($reviewer)
        ->test('pages::data-ingestion.cross-walks.index')
        ->assertStatus(200)
        ->assertSee('Dataset mapping')
        ->assertSee('Cross-walk summary')
        ->assertSee('Rows needing review')
        ->assertDontSee('Unmatched row review queue')
        ->assertDontSee('Canonical SHA cells');
});

it('mounts a cross-walk submenu route as the page SFC', function () {
    $reviewer = User::factory()->administrator()->create();
    $round = testActiveAccountingRound($reviewer, 'Cross-walk route round');

    $this->actingAs($reviewer)
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get(route('workspace.sources.crosswalks.view', ['crosswalkView' => 'mapping-history', 'tab' => 'unmapped']))
        ->assertSuccessful()
        ->assertSee('Mapping history')
        ->assertSee('Unmatched row review queue');
});
