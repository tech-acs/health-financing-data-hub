<?php

use App\Models\AuthorizationEvent;
use App\Models\User;
use Livewire\Livewire;

it('renders the governance audit for an instance administrator', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    AuthorizationEvent::create([
        'event_type' => 'approval_allowed',
        'actor_user_id' => $administrator->id,
        'target_user_id' => $administrator->id,
        'country_code' => config('health_financing.instance.country_code'),
        'work_type' => 'package',
        'action' => 'approve:package',
        'decision' => 'allowed',
        'reason' => 'Approved through the governed workflow.',
    ]);

    $this->actingAs($administrator)
        ->get(route('workspace.governance.audit'))
        ->assertSuccessful()
        ->assertSee('Governance audit')
        ->assertSee('Approval Allowed');
});

it('denies governance audit access without its permission', function () {
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test('pages::governance.audit.index')
        ->assertForbidden();
});

it('filters governance audit events by outcome tabs', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    AuthorizationEvent::create([
        'actor_user_id' => $administrator->id,
        'target_user_id' => $administrator->id,
        'country_code' => config('health_financing.instance.country_code'),
        'decision' => 'allowed',
        'event_type' => 'approval_allowed',
    ]);
    AuthorizationEvent::create([
        'actor_user_id' => $administrator->id,
        'target_user_id' => $administrator->id,
        'country_code' => config('health_financing.instance.country_code'),
        'decision' => 'blocked',
        'event_type' => 'approval_blocked',
    ]);
    AuthorizationEvent::create([
        'actor_user_id' => $administrator->id,
        'target_user_id' => $administrator->id,
        'country_code' => config('health_financing.instance.country_code'),
        'decision' => null,
        'event_type' => 'role_assigned',
    ]);

    $this->actingAs($administrator)
        ->get(route('workspace.governance.audit', ['status' => 'allowed']))
        ->assertSuccessful()
        ->assertSee('Allowed')
        ->assertSee('Approval Allowed')
        ->assertDontSee('Approval Blocked');
});
