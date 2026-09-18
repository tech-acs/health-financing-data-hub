<?php

use App\Models\AccountingRound;
use App\Models\ApprovalWork;
use App\Models\AuthorizationEvent;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\RoleDefinitionService;
use Database\Seeders\ApplicationRolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

function roleAuthorizationActiveRound(User $creator): AccountingRound
{
    return AccountingRound::query()->create([
        'round_id' => (string) str()->uuid(),
        'country_code' => config('health_financing.instance.country_code'),
        'name' => 'Role authorization test round',
        'purpose' => 'Exercise round-scoped authorization.',
        'analytical_scope' => 'National health expenditure.',
        'methodology_version' => 'SHA 2011',
        'reporting_currency' => 'ETB',
        'currency_basis' => 'current_local_currency',
        'status' => 'OPEN',
        'created_by_user_id' => $creator->id,
        'opened_at' => now(),
    ]);
}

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

test('an administrator cannot assign the same role over an overlapping window', function () {
    $administrator = User::factory()->administrator()->create();
    $target = User::factory()->create();

    RoleAssignment::factory()->create([
        'user_id' => $target->id,
        'assigned_by_user_id' => $administrator->id,
        'role' => 'approver',
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addMonth(),
    ]);

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.index')
        ->set('targetUserId', $target->id)
        ->set('effectiveFrom', now()->toDateString())
        ->set('effectiveUntil', now()->addWeek()->toDateString())
        ->set('reason', 'Duplicate assignment attempt')
        ->call('assignRole')
        ->assertHasErrors('role');

    expect(RoleAssignment::query()->where('user_id', $target->id)->count())->toBe(1);
});

test('delegation cannot create an overlapping assignment for the target user', function () {
    $administrator = User::factory()->administrator()->create();
    $source = User::factory()->create();
    $target = User::factory()->create();

    $assignment = RoleAssignment::factory()->create([
        'user_id' => $source->id,
        'assigned_by_user_id' => $administrator->id,
        'role' => 'approver',
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addMonth(),
    ]);
    RoleAssignment::factory()->create([
        'user_id' => $target->id,
        'assigned_by_user_id' => $administrator->id,
        'role' => 'approver',
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addMonth(),
    ]);

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.users.index')
        ->call('delegateRole', $assignment->id, $target->id, 'Duplicate delegation attempt')
        ->assertHasErrors('role');

    expect(RoleAssignment::query()->where('delegated_from_id', $assignment->id)->exists())->toBeFalse();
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
        ->test('pages::governance.access.users.index')
        ->assertSee('Delegate')
        ->assertSee('Expire')
        ->assertSee('Revoke')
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
        ->test('pages::governance.access.users.index')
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
        ->assertSee('Assign application role')
        ->assertDontSee('Current role assignments');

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

test('an administrator can create a user from the dedicated users page', function () {
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)
        ->get(route('administration.users.create'))
        ->assertSuccessful()
        ->assertSee('Create user')
        ->assertSee('New user');

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.users.index')
        ->set('newUserName', 'New Analyst')
        ->set('newUserEmail', 'new.analyst@example.test')
        ->set('newUserPassword', 'a-secure-password-123')
        ->set('newUserPasswordConfirmation', 'a-secure-password-123')
        ->call('createUser')
        ->assertHasNoErrors()
        ->assertRedirect(route('administration.users', ['created' => '1']));

    $user = User::query()->where('email', 'new.analyst@example.test')->firstOrFail();

    expect($user->name)->toBe('New Analyst')
        ->and(Hash::check('a-secure-password-123', $user->password))->toBeTrue();
});

test('access review starts without a user selected', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.authorization.index')
        ->assertSet('reviewUserId', null)
        ->assertSee('Select a user to review their assignments and run an approval check.')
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

test('the assignment role select excludes the administrator role and the users page lists administrators', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.index')
        ->assertSee('Approver')
        ->assertDontSee('Administrator');

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.users.index')
        ->assertSee('Users')
        ->assertSee($administrator->name)
        ->assertSee('Administrator');
});

test('approval workspaces require a current assignment for the matching action', function () {
    $administrator = User::factory()->administrator()->create();
    $packageApprover = User::factory()->create();
    $round = roleAuthorizationActiveRound($administrator);

    RoleAssignment::factory()->create([
        'user_id' => $packageApprover->id,
        'assigned_by_user_id' => $administrator->id,
        'actions' => ['approve:package'],
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addDay(),
    ]);
    $packageApprover->assignRole('approver');

    $this->actingAs($packageApprover)
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get('/workspace/releases')
        ->assertSuccessful();

    $this->actingAs($packageApprover)
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get('/workspace/sources/cross-walks')
        ->assertSuccessful();

    RoleAssignment::query()
        ->whereBelongsTo($packageApprover)
        ->update(['effective_until' => now()->subMinute()]);

    $this->actingAs($packageApprover->fresh())
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get('/workspace/releases')
        ->assertSuccessful();

    $this->actingAs($packageApprover->fresh())
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get('/workspace/releases/create')
        ->assertForbidden();
});

test('read permission does not grant release package mutation access', function () {
    $this->seed(ApplicationRolesAndPermissionsSeeder::class);
    $reader = User::factory()->create();
    $reader->givePermissionTo('view:release-packages');
    $round = roleAuthorizationActiveRound($reader);

    $this->actingAs($reader)
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get('/workspace/releases')
        ->assertSuccessful();

    $this->actingAs($reader)
        ->withSession(['health_financing.accounting_round_id' => $round->id])
        ->get('/workspace/releases/create')
        ->assertForbidden();
});
