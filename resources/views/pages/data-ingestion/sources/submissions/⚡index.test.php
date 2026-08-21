<?php

use App\Models\User;
use Livewire\Livewire;

it('renders the source submissions page SFC for an authorized submitter', function () {
    $submitter = User::factory()->create();

    Livewire::actingAs($submitter)
        ->test('pages::data-ingestion.sources.submissions.index')
        ->assertStatus(200)
        ->assertSee('Source datasets')
        ->assertSee('Data-submission intake workspace');
});

it('mounts the sources route as the page SFC', function () {
    $submitter = User::factory()->create();

    $this->actingAs($submitter)
        ->get(route('workspace.sources.index'))
        ->assertSuccessful()
        ->assertSee('Source datasets');
});
