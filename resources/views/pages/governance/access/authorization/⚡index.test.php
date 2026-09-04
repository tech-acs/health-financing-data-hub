<?php

use App\Models\ApprovalWork;
use App\Models\AuthorizationEvent;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Services\ApprovalService;
use Livewire\Livewire;

it('renders the authorization and audit SFC for an administrator', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.authorization.index')
        ->assertStatus(200)
        ->assertSee('Authorization review')
        ->assertSee('Approval check')
        ->assertSee('Audit ledger');
});

it('shows a user role assignments and current approval actions in access review', function () {
    $administrator = User::factory()->administrator()->create();
    $approver = User::factory()->create();

    RoleAssignment::factory()->create([
        'user_id' => $approver->id,
        'assigned_by_user_id' => $administrator->id,
        'role' => 'approver',
        'actions' => null,
        'effective_from' => now()->subDay(),
        'effective_until' => now()->addMonth(),
    ]);
    $approver->assignRole('approver');

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.authorization.index')
        ->set('reviewUserId', $approver->id)
        ->assertSet('currentApproveActions', [
            'approve:source',
            'approve:grant',
            'approve:mapping',
            'approve:review',
            'approve:package',
            'approve:indicator',
            'approve:reference',
            'approve:disclosure',
            'approve:report',
        ])
        ->assertSee('Approver')
        ->assertSee('Approval permissions')
        ->assertSee('approve:package');
});

it('clears a previous approval verdict when the reviewed user changes', function () {
    $administrator = User::factory()->administrator()->create();
    $firstUser = User::factory()->create();
    $secondUser = User::factory()->create();

    $component = Livewire::actingAs($administrator)
        ->test('pages::governance.access.authorization.index')
        ->set('verdict', ['decision' => 'allowed', 'reason' => null])
        ->set('reviewUserId', $firstUser->id);

    $component
        ->assertSet('reviewUserId', $firstUser->id)
        ->assertSet('verdict', null)
        ->set('verdict', ['decision' => 'blocked', 'reason' => 'role_not_authorized'])
        ->set('reviewUserId', $secondUser->id)
        ->assertSet('verdict', null);
});

it('reports an allowed verdict without recording an audit event', function () {
    $administrator = User::factory()->administrator()->create();
    $approver = User::factory()->create();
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

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.authorization.index')
        ->set('reviewUserId', $approver->id)
        ->set('workId', $approvalWork->id)
        ->set('action', 'approve:package')
        ->call('runCheck')
        ->assertHasNoErrors()
        ->assertSet('verdict.decision', 'allowed');

    expect(AuthorizationEvent::query()->count())->toBe(0);
});

it('explains why a check is blocked without recording an audit event', function () {
    $administrator = User::factory()->administrator()->create();
    $approver = User::factory()->create();
    $selfOwnedWork = ApprovalWork::factory()->create(['owner_id' => $approver->id]);

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.authorization.index')
        ->set('reviewUserId', $approver->id)
        ->set('workId', $selfOwnedWork->id)
        ->set('action', 'approve:package')
        ->call('runCheck')
        ->assertHasNoErrors()
        ->assertSet('verdict.decision', 'blocked')
        ->assertSet('verdict.reason', 'self_approval');

    expect(AuthorizationEvent::query()->count())->toBe(0);
});

it('reports an action work mismatch for the wrong approval action', function () {
    $administrator = User::factory()->administrator()->create();
    $approver = User::factory()->create();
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

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.authorization.index')
        ->set('reviewUserId', $approver->id)
        ->set('workId', $approvalWork->id)
        ->set('action', 'approve:source')
        ->call('runCheck')
        ->assertHasNoErrors()
        ->assertSet('verdict.decision', 'blocked')
        ->assertSet('verdict.reason', 'action_work_mismatch');
});

it('reports when the user has no authorized assignment', function () {
    $administrator = User::factory()->administrator()->create();
    $reviewer = User::factory()->create();
    $approvalWork = ApprovalWork::factory()->create();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.authorization.index')
        ->set('reviewUserId', $reviewer->id)
        ->set('workId', $approvalWork->id)
        ->set('action', 'approve:package')
        ->call('runCheck')
        ->assertHasNoErrors()
        ->assertSet('verdict.decision', 'blocked')
        ->assertSet('verdict.reason', 'role_not_authorized');
});

it('reports self approval as allowed when the local gate is enabled', function () {
    config(['health_financing.governance.allow_self_approval' => true]);

    $administrator = User::factory()->administrator()->create();
    $approver = User::factory()->create();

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

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.authorization.index')
        ->set('reviewUserId', $approver->id)
        ->set('workId', $selfOwnedWork->id)
        ->set('action', 'approve:package')
        ->call('runCheck')
        ->assertHasNoErrors()
        ->assertSet('verdict.decision', 'allowed')
        ->assertSet('verdict.reason', 'self_approval_local');

    expect(AuthorizationEvent::query()->count())->toBe(0);
});

it('surfaces recorded authorization events in the audit ledger', function () {
    $administrator = User::factory()->administrator()->create();
    $approver = User::factory()->create();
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

    app(ApprovalService::class)->check($approver, ['work_id' => $approvalWork->id, 'action' => 'approve:package']);

    AuthorizationEvent::create([
        'event_type' => 'role_delegated',
        'actor_user_id' => $administrator->id,
        'target_user_id' => $approver->id,
        'country_code' => 'ETH',
        'reason' => 'Temporary package review delegation',
    ]);

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.authorization.index')
        ->assertSee('Approval Allowed')
        ->assertSee($subjectOwner->name)
        ->assertSee('Role Delegated')
        ->assertSee('Temporary package review delegation');
});

it('does not let regular users run authorization checks', function () {
    $regular = User::factory()->create();
    $approvalWork = ApprovalWork::factory()->create();

    Livewire::actingAs($regular)
        ->test('pages::governance.access.authorization.index')
        ->set('reviewUserId', $regular->id)
        ->set('workId', $approvalWork->id)
        ->call('runCheck')
        ->assertForbidden();
});

it('does not pre-select a user for review', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.authorization.index')
        ->assertSet('reviewUserId', null);
});

it('surfaces a validation error when the work item is missing', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.authorization.index')
        ->call('runCheck')
        ->assertHasErrors(['workId' => 'required']);
});
