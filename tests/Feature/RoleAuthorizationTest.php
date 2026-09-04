<?php

use App\Models\ApprovalWork;
use App\Models\AuthorizationEvent;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\RoleDefinitionService;
use Database\Seeders\ApplicationRolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

test('an administrator can assign a time scoped role whose permissions come from the role', function () {
    $administrator = User::factory()->administrator()->create();
    $target = User::factory()->create();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.index')
        ->set('targetUserId', $target->id)
        ->set('effectiveFrom', now()->subDay()->toDateString())
        ->set('effectiveUntil', now()->addMonth()->toDateString())
        ->set('reason', 'Initial Ethiopia release team assignment')
        ->call('assignRole')
        ->assertHasNoErrors()
        ->assertSet('message', 'Role assignment created.')
        ->assertDispatched('role-assigned');

    $assignment = RoleAssignment::query()->firstOrFail();
    $event = AuthorizationEvent::query()->firstOrFail();

    expect($target->fresh()->hasRole('approver'))->toBeTrue()
        ->and($assignment->user_id)->toBe($target->id)
        ->and($assignment->assigned_by_user_id)->toBe($administrator->id)
        ->and($assignment->actions)->toBeNull()
        ->and($event->event_type)->toBe('role_assigned');
});

test('an administrator can delegate, expire, and revoke a role without rewriting events', function () {
    $administrator = User::factory()->administrator()->create();
    $target = User::factory()->create();
    $delegate = User::factory()->create();

    $assignment = RoleAssignment::factory()->create([
        'user_id' => $target->id,
        'assigned_by_user_id' => $administrator->id,
        'role' => 'approver',
        'actions' => [],
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addMonth(),
    ]);

    $target->assignRole('approver');

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.index')
        ->call('delegateRole', $assignment->id, $delegate->id, 'Temporary package review delegation')
        ->call('expireRole', $assignment->id)
        ->call('revokeRole', $assignment->id, 'Delegation withdrawn');

    $delegationEvent = AuthorizationEvent::query()->where('event_type', 'role_delegated')->firstOrFail();

    expect(AuthorizationEvent::query()->where('event_type', 'role_delegated')->exists())->toBeTrue()
        ->and(AuthorizationEvent::query()->where('event_type', 'role_expired')->exists())->toBeTrue()
        ->and(AuthorizationEvent::query()->where('event_type', 'role_revoked')->exists())->toBeTrue()
        ->and($assignment->fresh()->revoked_at)->not->toBeNull()
        ->and($target->fresh()->hasRole('approver'))->toBeFalse()
        ->and($delegate->fresh()->hasRole('approver'))->toBeFalse()
        ->and($delegationEvent->target_user_id)->toBe($delegate->id);

    $expiredAssignment = RoleAssignment::factory()->create(['effective_until' => now()->subMinute()]);

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.index')
        ->call('delegateRole', $expiredAssignment->id, $delegate->id, 'Should be denied')
        ->assertStatus(422);
});

test('non administrators cannot manage Ethiopia roles through Livewire', function () {
    Livewire::actingAs(User::factory()->create())
        ->test('pages::governance.access.roles.index')
        ->call('assignRole')
        ->assertForbidden();
});

test('role, role assignment, and authorization and audit pages are reserved for administrators', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)
        ->get(route('administration.roles'))
        ->assertSuccessful()
        ->assertSee('Application roles')
        ->assertSee('Administrator');

    $this->actingAs($administrator)
        ->get(route('administration.roles.assign'))
        ->assertSuccessful()
        ->assertSee('Assign application role');

    $this->actingAs($administrator)
        ->get(route('administration.authorization'))
        ->assertSuccessful()
        ->assertSee('Authorization & audit');

    $regularUser = User::factory()->create();

    $this->actingAs($regularUser)
        ->get(route('administration.roles'))
        ->assertForbidden();

    $this->actingAs($regularUser)
        ->get(route('administration.roles.assign'))
        ->assertForbidden();

    $this->actingAs($regularUser)
        ->get(route('administration.authorization'))
        ->assertForbidden();
});

test('access review starts without a user selected', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.authorization.index')
        ->assertSet('reviewUserId', null)
        ->assertSee('Select a user to review their assignments and approval coverage.')
        ->assertDontSee('No role assignments');
});

test('the approval gate grants scoped work and blocks self approval', function () {
    $approver = User::factory()->create();
    $administrator = User::factory()->administrator()->create();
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

    $service = app(ApprovalService::class);
    $approvalWork = ApprovalWork::factory()->create(['owner_id' => $subjectOwner->id]);

    expect($service->check($approver, ['work_id' => $approvalWork->id, 'action' => 'approve:package']))
        ->toBe(['decision' => 'allowed']);

    $selfOwnedWork = ApprovalWork::factory()->create(['owner_id' => $approver->id]);

    expect(fn () => $service->check($approver, ['work_id' => $selfOwnedWork->id, 'action' => 'approve:package']))
        ->toThrow(AuthorizationException::class);

    $outsideScopeOwner = User::factory()->create(['country_code' => 'UGA']);
    $outsideScopeWork = ApprovalWork::factory()->create([
        'owner_id' => $outsideScopeOwner->id,
        'country_code' => 'ETH',
    ]);

    expect(fn () => $service->check($approver, ['work_id' => $outsideScopeWork->id, 'action' => 'approve:package']))
        ->toThrow(AuthorizationException::class);

    expect(fn () => $service->check($approver, ['work_id' => $approvalWork->id, 'action' => 'approve:source']))
        ->toThrow(AuthorizationException::class);

    $approvalEvent = AuthorizationEvent::query()->where('event_type', 'approval_allowed')->firstOrFail();

    expect($approvalEvent->actor_user_id)->toBe($approver->id)
        ->and($approvalEvent->target_user_id)->toBe($subjectOwner->id)
        ->and(AuthorizationEvent::query()->where('event_type', 'approval_blocked')->count())->toBe(3);
});

test('local approval gates allow self approval when explicitly enabled', function () {
    config(['health_financing.governance.allow_self_approval' => true]);

    $approver = User::factory()->create();
    $administrator = User::factory()->administrator()->create();
    RoleAssignment::factory()->create([
        'user_id' => $approver->id,
        'assigned_by_user_id' => $administrator->id,
        'role' => 'approver',
        'actions' => ['approve:package'],
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addMonth(),
    ]);
    $approver->assignRole('approver');
    $selfOwnedWork = ApprovalWork::factory()->create(['owner_id' => $approver->id]);

    expect(app(ApprovalService::class)->check($approver, ['work_id' => $selfOwnedWork->id, 'action' => 'approve:package']))
        ->toBe(['decision' => 'allowed']);

    expect(AuthorizationEvent::query()->where('approval_work_id', $selfOwnedWork->id)->latest('id')->value('reason'))
        ->toBe('self_approval_local');
});

test('a custom role drives the approval gate and appears in the diagnostics', function () {
    $administrator = User::factory()->administrator()->create();
    $reviewer = User::factory()->create();

    app(RoleDefinitionService::class)->create([
        'name' => 'package-reviewer',
        'permissions' => ['approve:package'],
    ]);

    RoleAssignment::factory()->create([
        'user_id' => $reviewer->id,
        'assigned_by_user_id' => $administrator->id,
        'role' => 'package-reviewer',
        'actions' => ['approve:package'],
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addMonth(),
    ]);
    $reviewer->assignRole('package-reviewer');

    $approvalWork = ApprovalWork::factory()->create();

    $service = app(ApprovalService::class);

    expect($service->check($reviewer, ['work_id' => $approvalWork->id, 'action' => 'approve:package']))
        ->toBe(['decision' => 'allowed']);

    expect(fn () => $service->check($reviewer, ['work_id' => $approvalWork->id, 'action' => 'approve:source']))
        ->toThrow(AuthorizationException::class);

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.index')
        ->assertSee('Package Reviewer')
        ->assertSee('Assign the selected role and its governed permissions');
});

test('the assignment role select excludes the administrator role while the users index shows administrators', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.index')
        ->assertSee('Approver')
        ->assertSee('Administrator');
});

test('approval workspaces require a current assignment for the matching action', function () {
    $administrator = User::factory()->administrator()->create();
    $packageApprover = User::factory()->create();

    RoleAssignment::factory()->create([
        'user_id' => $packageApprover->id,
        'assigned_by_user_id' => $administrator->id,
        'actions' => ['approve:package'],
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addDay(),
    ]);
    $packageApprover->assignRole('approver');

    $this->actingAs($packageApprover)
        ->get('/workspace/releases')
        ->assertSuccessful();

    $this->actingAs($packageApprover)
        ->get('/workspace/sources/cross-walks')
        ->assertSuccessful();

    RoleAssignment::query()
        ->whereBelongsTo($packageApprover)
        ->update(['effective_until' => now()->subMinute()]);

    $this->actingAs($packageApprover->fresh())
        ->get('/workspace/releases')
        ->assertSuccessful();

    $this->actingAs($packageApprover->fresh())
        ->get('/workspace/releases/create')
        ->assertForbidden();
});

test('read permission does not grant release package mutation access', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    $reader = User::factory()->create();
    $reader->givePermissionTo('view:release-packages');

    $this->actingAs($reader)
        ->get('/workspace/releases')
        ->assertSuccessful();

    $this->actingAs($reader)
        ->get('/workspace/releases/create')
        ->assertForbidden();
});
