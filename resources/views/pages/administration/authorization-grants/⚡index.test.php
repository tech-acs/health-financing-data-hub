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

it('shows pending retention review and records the isolation decision through the administrator page', function () {
    $administrator = User::factory()->administrator()->create();
    $grant = SourceAuthorizationGrant::factory()->create([
        'status' => 'ACTIVE', 'concepts' => ['budget'], 'periods' => ['2024'],
        'geographies' => ['national'], 'operations' => ['access', 'retention'],
    ]);
    $withdrawal = app(\App\Services\SourceAuthorizationGrantService::class)->withdraw($administrator, $grant, [
        'concept' => 'budget', 'period' => '2024', 'geography' => 'national', 'operations' => ['retention'],
    ], 'Source owner ended retention.');

    Livewire::actingAs($administrator)->test('pages::administration.authorization-grants.index')
        ->set('action', 'withdraw')->set('actionGrantId', $grant->id)
        ->assertSee('Pending Review')
        ->set('retentionNotes.'.$withdrawal->id, 'Material is shared and requires isolation before purging.')
        ->call('reviewRetention', $withdrawal->id, 'isolation_required')
        ->assertSet('message', 'Material remains quarantined pending isolation and disposal.');

    expect($withdrawal->fresh()->retention_status)->toBe('ISOLATION_REQUIRED')
        ->and($withdrawal->fresh()->retention_reviewed_by_user_id)->toBe($administrator->id);
});
