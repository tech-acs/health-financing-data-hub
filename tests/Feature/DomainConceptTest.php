<?php

use App\Models\DomainConcept;
use App\Models\User;
use Livewire\Livewire;

test('domain concept catalogue contains the five controlled domains', function () {
    expect(DomainConcept::query()->count())->toBe(73)
        ->and(DomainConcept::query()->distinct('domain')->count('domain'))->toBe(5);

    $this->actingAs(User::factory()->instanceAdministrator()->create())
        ->get('/administration/domain-concepts')
        ->assertSuccessful()
        ->assertSee('Economic growth')
        ->assertSee('Financing System')
        ->assertSee('Health-financing system');
});

test('an administrator can create, edit, archive, and reactivate a domain concept', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::administration.domain-concepts.index')
        ->set('domain', 'health_system')
        ->set('name', 'Care quality index')
        ->assertSet('code', 'care_quality_index')
        ->call('saveConcept')
        ->assertRedirect('/administration/domain-concepts?saved=1');

    $concept = DomainConcept::query()->where('code', 'care_quality_index')->firstOrFail();

    Livewire::actingAs($administrator)
        ->test('pages::administration.domain-concepts.index')
        ->call('archiveConcept', $concept->id)
        ->assertRedirect('/administration/domain-concepts?archived=1');

    expect($concept->fresh()->is_active)->toBeFalse();

    Livewire::actingAs($administrator)
        ->test('pages::administration.domain-concepts.index')
        ->call('reactivateConcept', $concept->id)
        ->assertRedirect('/administration/domain-concepts?reactivated=1');

    expect($concept->fresh()->is_active)->toBeTrue();
});
