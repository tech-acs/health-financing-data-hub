<?php

use App\Models\ApprovalWork;
use App\Models\AuthorizationEvent;
use App\Models\RoleAssignment;
use App\Models\User;

test('an instance administrator can assign an action and time scoped approver role', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $target = User::factory()->create();

    $response = $this->actingAs($administrator)->postJson('/api/v1/roles', [
        'target_user_id' => $target->id,
        'role' => 'approver',
        'actions' => ['approve:source', 'approve:package'],
        'effective_from' => now()->subDay()->toDateTimeString(),
        'effective_until' => now()->addMonth()->toDateTimeString(),
        'reason' => 'Initial Ethiopia release team assignment',
        'release_context' => '2026.2',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.role', 'approver')
        ->assertJsonPath('data.country_code', 'ETH')
        ->assertJsonPath('data.actions.0', 'approve:source');

    $assignment = RoleAssignment::query()->firstOrFail();
    $event = AuthorizationEvent::query()->firstOrFail();

    expect($assignment->user_id)->toBe($target->id)
        ->and($assignment->assigned_by_user_id)->toBe($administrator->id)
        ->and($event->event_type)->toBe('role_assigned')
        ->and($event->actor_user_id)->toBe($administrator->id)
        ->and($event->target_user_id)->toBe($target->id)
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

    $this->actingAs($administrator)
        ->postJson("/api/v1/roles/{$assignment->id}/delegate", [
            'target_user_id' => $delegate->id,
            'reason' => 'Temporary package review delegation',
            'release_context' => '2026.2',
        ])
        ->assertSuccessful();

    $this->actingAs($administrator)
        ->postJson("/api/v1/roles/{$assignment->id}/expire")
        ->assertSuccessful();

    $this->actingAs($administrator)
        ->postJson("/api/v1/roles/{$assignment->id}/revoke", [
            'reason' => 'Delegation withdrawn',
            'release_context' => '2026.2',
        ])
        ->assertSuccessful();

    expect(AuthorizationEvent::query()->where('role_assignment_id', $assignment->id)->count())->toBe(2)
        ->and(AuthorizationEvent::query()->where('event_type', 'role_delegated')->exists())->toBeTrue()
        ->and(AuthorizationEvent::query()->where('event_type', 'role_expired')->exists())->toBeTrue()
        ->and(AuthorizationEvent::query()->where('event_type', 'role_revoked')->exists())->toBeTrue();

    $delegationEvent = AuthorizationEvent::query()->where('event_type', 'role_delegated')->firstOrFail();

    expect($assignment->fresh()->revoked_at)->not->toBeNull()
        ->and($delegationEvent->target_user_id)->toBe($delegate->id)
        ->and($delegationEvent->role_assignment_id)->not->toBe($assignment->id);

    $otherCountryAssignment = RoleAssignment::factory()->create(['country_code' => 'UGA']);

    $this->actingAs($administrator)
        ->postJson("/api/v1/roles/{$otherCountryAssignment->id}/revoke", [
            'reason' => 'Should be denied',
        ])
        ->assertForbidden();

    $expiredAssignment = RoleAssignment::factory()->create([
        'effective_until' => now()->subMinute(),
    ]);

    $this->actingAs($administrator)
        ->postJson("/api/v1/roles/{$expiredAssignment->id}/delegate", [
            'target_user_id' => $delegate->id,
            'reason' => 'Should be denied',
        ])
        ->assertUnprocessable();
});

test('non administrators cannot manage Ethiopia roles', function () {
    $this->actingAs(User::factory()->create())
        ->postJson('/api/v1/roles', [])
        ->assertForbidden();
});

test('approver permission is granted for scoped work and self approval is blocked', function () {
    $approver = User::factory()->create();
    $administrator = User::factory()->instanceAdministrator()->create();
    $subjectOwner = User::factory()->create();

    $assignment = RoleAssignment::factory()->create([
        'user_id' => $approver->id,
        'assigned_by_user_id' => $administrator->id,
        'role' => 'approver',
        'actions' => ['approve:package'],
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addMonth(),
    ]);
    $approvalWork = ApprovalWork::factory()->create(['owner_id' => $subjectOwner->id]);

    $this->actingAs($approver)
        ->postJson('/api/v1/approvals/check', [
            'action' => 'approve:package',
            'work_id' => $approvalWork->id,
        ])
        ->assertSuccessful()
        ->assertJsonPath('decision', 'allowed');

    $this->actingAs($approver)
        ->postJson('/api/v1/approvals/check', [
            'action' => 'approve:package',
            'work_id' => ApprovalWork::factory()->create(['owner_id' => $approver->id])->id,
        ])
        ->assertForbidden();

    $outsideScopeOwner = User::factory()->create(['country_code' => 'UGA']);
    $outsideScopeWork = ApprovalWork::factory()->create([
        'owner_id' => $outsideScopeOwner->id,
        'country_code' => 'ETH',
    ]);

    $this->actingAs($approver)
        ->postJson('/api/v1/approvals/check', [
            'action' => 'approve:package',
            'work_id' => $outsideScopeWork->id,
        ])
        ->assertForbidden();

    $this->actingAs($approver)
        ->postJson('/api/v1/approvals/check', [
            'action' => 'approve:source',
            'work_id' => $approvalWork->id,
        ])
        ->assertForbidden();

    $approvalEvent = AuthorizationEvent::query()->where('event_type', 'approval_allowed')->firstOrFail();

    expect(AuthorizationEvent::query()->where('event_type', 'approval_allowed')->exists())->toBeTrue()
        ->and(AuthorizationEvent::query()->where('event_type', 'approval_blocked')->exists())->toBeTrue()
        ->and($approvalEvent->actor_user_id)->toBe($approver->id)
        ->and($approvalEvent->target_user_id)->toBe($subjectOwner->id)
        ->and($approvalEvent->release_context)->toBe('2026.2')
        ->and($assignment->fresh()->revoked_at)->toBeNull();
});
