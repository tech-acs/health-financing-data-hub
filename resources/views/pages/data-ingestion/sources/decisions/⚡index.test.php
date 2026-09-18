<?php

use App\Models\User;
use App\Models\SourceRow;
use App\Models\StagedSource;
use Livewire\Livewire;

it('renders the source decisions page SFC for an authorized reviewer', function () {
    $reviewer = User::factory()->administrator()->create();
    $round = testActiveAccountingRound($reviewer, 'Source decision SFC round');
    $this->withSession(['health_financing.accounting_round_id' => $round->id]);

    Livewire::actingAs($reviewer)
        ->test('pages::data-ingestion.sources.decisions.index')
        ->assertStatus(200)
        ->assertSee('Source-of-record decisions')
        ->assertSee('Source-of-record decision register')
        ->assertSee('Add decision');
});

it('mounts the source decisions route as the page SFC', function () {
    $reviewer = User::factory()->administrator()->create();
    $round = testActiveAccountingRound($reviewer, 'Source decision route round');

    $this->actingAs($reviewer)
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get(route('workspace.sources.decisions'))
        ->assertSuccessful()
        ->assertSee('Source-of-record decisions');
});

it('reveals compatible candidate assessments after an upstream scope is selected', function () {
    $reviewer = User::factory()->administrator()->create();
    $round = testActiveAccountingRound($reviewer, 'Source decision candidate SFC round');
    $this->withSession(['health_financing.accounting_round_id' => $round->id]);
    $source = StagedSource::factory()->create();
    $row = SourceRow::factory()->for($source)->create();

    Livewire::actingAs($reviewer)
        ->test('pages::data-ingestion.sources.decisions.index')
        ->call('create')
        ->assertSee('Upstream decision scope')
        ->assertDontSee('Candidate value')
        ->set('scopeSourceRowId', $row->id)
        ->assertSeeHtml('wire:model.live="candidateIds"')
        ->set('candidateIds', [$source->id])
        ->assertSee('Authority')
        ->assertSee('Reproducibility');
});
