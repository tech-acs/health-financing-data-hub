<?php

use App\Models\ApprovalWork;
use App\Models\RoleAssignment;
use App\Models\StatisticalReleasePackage;
use App\Models\User;
use Livewire\Livewire;

it('renders the governance approval inbox for an authorized approver', function () {
    $approver = User::factory()->create();
    $approver->assignRole('approver');
    RoleAssignment::factory()->create(['user_id' => $approver->id, 'actions' => ['approve:package']]);

    $this->actingAs($approver)
        ->get(route('workspace.governance.approvals'))
        ->assertSuccessful()
        ->assertSee('Approval inbox')
        ->assertSee('Awaiting my approval');
});

it('shows approval work matching permissions carried by the users active role', function () {
    $approver = User::factory()->create();
    $approver->assignRole('approver');
    RoleAssignment::factory()->create(['user_id' => $approver->id, 'actions' => ['approve:package']]);
    $owner = User::factory()->create();

    $package = StatisticalReleasePackage::factory()->create(['created_by_user_id' => $owner->id, 'version' => 'release-awaiting']);
    ApprovalWork::factory()->create([
        'work_type' => 'package',
        'owner_id' => $owner->id,
        'subject_type' => $package->getMorphClass(),
        'subject_id' => $package->id,
        'action' => 'approve:package',
    ]);

    $otherPackage = StatisticalReleasePackage::factory()->create(['created_by_user_id' => $owner->id, 'version' => 'release-other-action']);
    ApprovalWork::factory()->create([
        'work_type' => 'package',
        'owner_id' => $owner->id,
        'subject_type' => $otherPackage->getMorphClass(),
        'subject_id' => $otherPackage->id,
        'action' => 'approve:indicator',
    ]);

    Livewire::actingAs($approver)
        ->test('pages::governance.approvals.index')
        ->assertSee('release-awaiting')
        ->assertSee('release-other-action');
});

it('shows locally self-approvable work in the awaiting inbox', function () {
    config(['health_financing.governance.allow_self_approval' => true]);
    $approver = User::factory()->administrator()->create();
    RoleAssignment::factory()->create(['user_id' => $approver->id, 'actions' => ['approve:package']]);
    $package = StatisticalReleasePackage::factory()->create(['created_by_user_id' => $approver->id, 'version' => 'release-self-approval']);
    ApprovalWork::factory()->create([
        'work_type' => 'package',
        'owner_id' => $approver->id,
        'subject_type' => $package->getMorphClass(),
        'subject_id' => $package->id,
        'action' => 'approve:package',
    ]);

    Livewire::actingAs($approver)
        ->test('pages::governance.approvals.index')
        ->assertSee('release-self-approval');
});

it('does not expose the approval inbox to users without its permission', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('workspace.governance.approvals'))
        ->assertForbidden();
});
