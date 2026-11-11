<?php

use App\Models\User;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceAuthorizationWithdrawal;
use Livewire\Livewire;

it('renders the source authorization grants page SFC for an administrator', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::administration.authorization-grants.index')
        ->assertStatus(200)
        ->assertDontSee('Register data provider')
        ->assertSee('Grant register');
});

it('mounts the source authorization route as the page SFC', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)
        ->get(route('administration.authorization-grants'))
        ->assertSuccessful()
        ->assertSee('Source authorization grants');
});

it('persists a scoped use withdrawal through the authorized action without revoking the grant', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget', 'insurance'], 'periods' => ['2024'],
        'geographies' => ['national'], 'operations' => ['access', 'reuse'],
    ]);

    Livewire::actingAs($administrator)->test('pages::administration.authorization-grants.index')
        ->set('action', 'withdraw')->set('actionGrantId', $grant->id)
        ->set('withdrawConcept', 'budget')->set('withdrawPeriod', '2024')
        ->set('withdrawGeography', 'national')->set('withdrawOperations', ['reuse'])
        ->set('actionReason', 'Source owner withdrew budget reuse.')
        ->call('executeAction')->assertRedirect(route('administration.authorization-grants'));

    expect($grant->fresh()->status->value)->toBe('ACTIVE')
        ->and(SourceAuthorizationWithdrawal::query()->where('source_authorization_grant_id', $grant->id)->sole()->operations)->toBe(['reuse']);

    $this->actingAs(User::factory()->create())
        ->get(route('administration.authorization-grants', ['action' => 'withdraw', 'grant' => $grant->id]))
        ->assertForbidden();
});
