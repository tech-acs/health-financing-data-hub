<?php

use App\Models\User;
use App\Models\StagedSource;
use Livewire\Livewire;

it('renders the source decisions page SFC for an authorized reviewer', function () {
    $reviewer = User::factory()->instanceAdministrator()->create();

    Livewire::actingAs($reviewer)
        ->test('pages::data-ingestion.sources.decisions.index')
        ->assertStatus(200)
        ->assertSee('Source-of-record decisions')
        ->assertSee('Source-of-record decision register')
        ->assertSee('Add decision');
});

it('mounts the source decisions route as the page SFC', function () {
    $reviewer = User::factory()->instanceAdministrator()->create();

    $this->actingAs($reviewer)
        ->get(route('workspace.sources.decisions'))
        ->assertSuccessful()
        ->assertSee('Source-of-record decisions');
});

it('reveals candidate assessments when a staged source is selected', function () {
    $reviewer = User::factory()->instanceAdministrator()->create();
    $source = StagedSource::factory()->create();

    Livewire::actingAs($reviewer)
        ->test('pages::data-ingestion.sources.decisions.index')
        ->call('create')
        ->assertSeeHtml('wire:model.live="candidateIds"')
        ->set('candidateIds', [$source->id])
        ->assertSee('Authority')
        ->assertSee('Reproducibility');
});
