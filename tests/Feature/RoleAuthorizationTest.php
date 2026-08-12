<?php

use App\Livewire\ApprovalGate;
use App\Livewire\RoleManagement;
use App\Models\ApprovalWork;
use App\Models\AuthorizationEvent;
use App\Models\RoleAssignment;
use App\Models\User;
use Livewire\Livewire;

test('an instance administrator can assign an action and time scoped approver role in Livewire', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $target = User::factory()->create();

    Livewire::actingAs($administrator)
        ->test(RoleManagement::class)
        ->set('targetUserId', $target->id)
        ->set('actions', ['approve:source', 'approve:package'])
        ->set('effectiveFrom', now()->subDay()->toDateString())
        ->set('effectiveUntil', now()->addMonth()->toDateString())
        ->set('reason', 'Initial Ethiopia release team assignment')
        ->set('releaseContext', '2026.2')
        ->call('assignRole')
        ->assertHasNoErrors()
        ->assertDispatched('role-assigned');

    $assignment = RoleAssignment::query()->firstOrFail();
    $event = AuthorizationEvent::query()->firstOrFail();

    expect($target->fresh()->hasRole('approver'))->toBeTrue()
        ->and($assignment->user_id)->toBe($target->id)
        ->and($assignment->assigned_by_user_id)->toBe($administrator->id)
        ->and($event->event_type)->toBe('role_assigned')
        ->and($event->release_context)->toBe('2026.2');
});

test('an administrator can delegate, expire, and revoke a role without rewriting events', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $target = User::factory()->create();
    $delegate = User::factory()->create();

    $assignment = RoleAssignment::factory()->create([
        'user_id' => $target->id,
        'assigned_by_user_id' => $administrator->id,
        'role' => 'approver',
        'actions' => ['approve:package'],
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addMonth(),
    ]);

    $target->assignRole('approver');

    Livewire::actingAs($administrator)
        ->test(RoleManagement::class)
        ->call('delegateRole', $assignment->id, $delegate->id, 'Temporary package review delegation', '2026.2')
        ->call('expireRole', $assignment->id)
        ->call('revokeRole', $assignment->id, 'Delegation withdrawn', '2026.2');

    $delegationEvent = AuthorizationEvent::query()->where('event_type', 'role_delegated')->firstOrFail();

    expect(AuthorizationEvent::query()->where('event_type', 'role_delegated')->exists())->toBeTrue()
        ->and(AuthorizationEvent::query()->where('event_type', 'role_expired')->exists())->toBeTrue()
        ->and(AuthorizationEvent::query()->where('event_type', 'role_revoked')->exists())->toBeTrue()
        ->and($assignment->fresh()->revoked_at)->not->toBeNull()
        ->and($target->fresh()->hasRole('approver'))->toBeFalse()
        ->and($delegate->fresh()->hasRole('approver'))->toBeFalse()
        ->and($delegationEvent->target_user_id)->toBe($delegate->id)
        ->and($delegationEvent->release_context)->toBe('2026.2');

    $otherCountryAssignment = RoleAssignment::factory()->create(['country_code' => 'UGA']);

    Livewire::actingAs($administrator)
        ->test(RoleManagement::class)
        ->call('revokeRole', $otherCountryAssignment->id, 'Should be denied')
        ->assertForbidden();

    $expiredAssignment = RoleAssignment::factory()->create(['effective_until' => now()->subMinute()]);

    Livewire::actingAs($administrator)
        ->test(RoleManagement::class)
        ->call('delegateRole', $expiredAssignment->id, $delegate->id, 'Should be denied')
        ->assertStatus(422);
});

test('non administrators cannot manage Ethiopia roles through Livewire', function () {
    Livewire::actingAs(User::factory()->create())
        ->test(RoleManagement::class)
        ->call('assignRole')
        ->assertForbidden();
});

test('the role management workspace is reserved for instance administrators', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    $this->actingAs($administrator)
        ->get('/administration/roles')
        ->assertSuccessful()
        ->assertSeeLivewire(RoleManagement::class);

    $this->actingAs(User::factory()->create())
        ->get('/administration/roles')
        ->assertForbidden();
});

test('the Livewire approval gate grants scoped work and blocks self approval', function () {
    $approver = User::factory()->create();
    $administrator = User::factory()->instanceAdministrator()->create();
    $subjectOwner = User::factory()->create();

    RoleAssignment::factory()->create([
        'user_id' => $approver->id,
        'assigned_by_user_id' => $administrator->id,
        'role' => 'approver',
        'actions' => ['approve:package'],
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addMonth(),
    ]);
    $approver->assignRole('approver');

    $approvalWork = ApprovalWork::factory()->create(['owner_id' => $subjectOwner->id]);

    Livewire::actingAs($approver)
        ->test(ApprovalGate::class)
        ->call('check', $approvalWork->id, 'approve:package')
        ->assertSet('decision', 'allowed');

    $selfOwnedWork = ApprovalWork::factory()->create(['owner_id' => $approver->id]);

    Livewire::actingAs($approver)
        ->test(ApprovalGate::class)
        ->call('check', $selfOwnedWork->id, 'approve:package')
        ->assertForbidden();

    $outsideScopeOwner = User::factory()->create(['country_code' => 'UGA']);
    $outsideScopeWork = ApprovalWork::factory()->create([
        'owner_id' => $outsideScopeOwner->id,
        'country_code' => 'ETH',
    ]);

    Livewire::actingAs($approver)
        ->test(ApprovalGate::class)
        ->call('check', $outsideScopeWork->id, 'approve:package')
        ->assertForbidden();

    Livewire::actingAs($approver)
        ->test(ApprovalGate::class)
        ->call('check', $approvalWork->id, 'approve:source')
        ->assertForbidden();

    $approvalEvent = AuthorizationEvent::query()->where('event_type', 'approval_allowed')->firstOrFail();

    expect($approvalEvent->actor_user_id)->toBe($approver->id)
        ->and($approvalEvent->target_user_id)->toBe($subjectOwner->id)
        ->and($approvalEvent->release_context)->toBe('2026.2');
});
