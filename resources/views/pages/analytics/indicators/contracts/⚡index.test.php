<?php

use App\Models\User;
use Database\Seeders\IndicatorContractPresetSeeder;
use Livewire\Livewire;

it('renders the indicator contracts page SFC for an authorized steward', function () {
    $steward = User::factory()->administrator()->create();
    $this->seed(IndicatorContractPresetSeeder::class);

    Livewire::actingAs($steward)
        ->test('pages::analytics.indicators.contracts.index')
        ->assertStatus(200)
        ->assertSee('Indicator templates')
        ->assertDontSee('Add contract')
        ->set('view', 'contracts')
        ->assertSee('Add contract')
        ->call('createReferenceView')
        ->assertSee('Source edition or release date, e.g. 2026-01.')
        ->assertSee('Reference period')
        ->assertSee('Source document URI')
        ->assertDontSee('Source artifact checksum, preferably SHA-256.')
        ->assertSee('Immutable input version, e.g. reference-v1.');
});

it('mounts an indicator workspace route as the page SFC', function () {
    $steward = User::factory()->administrator()->create();
    $this->seed(IndicatorContractPresetSeeder::class);

    $this->actingAs($steward)
        ->get(route('workspace.analytics.indicators.view', ['indicatorView' => 'catalogue']))
        ->assertSuccessful()
        ->assertSee('Indicator templates');
});

it('keeps status tabs on the indicator contracts view', function () {
    $steward = User::factory()->administrator()->create();

    Livewire::actingAs($steward)
        ->test('pages::analytics.indicators.contracts.index')
        ->set('view', 'contracts')
        ->assertSee('href="'.route('workspace.analytics.indicators.view', ['indicatorView' => 'contracts', 'status' => 'APPROVED']).'"', false);
});
