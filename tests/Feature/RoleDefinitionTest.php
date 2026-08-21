<?php

use App\Models\RoleAssignment;
use App\Models\User;
use App\Services\RoleDefinitionService;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

it('lets an instance administrator create a role with permissions through Livewire', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.catalogue')
        ->set('roleName', 'package-reviewer')
        ->set('selectedPermissions', ['approve:package', 'review release packages'])
        ->call('createRole')
        ->assertHasNoErrors()
        ->assertRedirect(route('administration.roles', ['created' => '1']));

    $role = Role::query()->where('name', 'package-reviewer')->firstOrFail();

    expect($role->guard_name)->toBe('web')
        ->and($role->permissions->pluck('name')->all())->toEqualCanonicalizing(['approve:package', 'review release packages']);
});

it('rejects a duplicate role name', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.catalogue')
        ->set('roleName', 'approver')
        ->call('createRole')
        ->assertHasErrors('roleName');
});

it('lets an instance administrator rename a role and sync its permissions and assignments', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $role = app(RoleDefinitionService::class)->create([
        'name' => 'package-reviewer',
        'permissions' => ['approve:package'],
    ]);
    RoleAssignment::factory()->create([
        'assigned_by_user_id' => $administrator->id,
        'role' => 'package-reviewer',
        'actions' => ['approve:package'],
    ]);

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.catalogue')
        ->set('roleId', $role->id)
        ->set('roleName', 'package-lead')
        ->set('selectedPermissions', ['approve:package', 'review release packages'])
        ->call('updateRole')
        ->assertHasNoErrors()
        ->assertRedirect(route('administration.roles', ['updated' => '1']));

    expect(Role::query()->where('name', 'package-lead')->exists())->toBeTrue()
        ->and(Role::query()->where('name', 'package-reviewer')->exists())->toBeFalse()
        ->and(RoleAssignment::query()->first()->role)->toBe('package-lead')
        ->and(Role::query()->where('name', 'package-lead')->firstOrFail()->permissions->pluck('name')->all())
        ->toEqualCanonicalizing(['approve:package', 'review release packages']);
});

it('blocks renaming the instance administrator role', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $role = Role::query()->where('name', 'instance-administrator')->firstOrFail();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.catalogue')
        ->set('roleId', $role->id)
        ->set('roleName', 'super-admin')
        ->call('updateRole')
        ->assertHasErrors('role');
});

it('blocks deleting system roles', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $approver = Role::query()->where('name', 'approver')->firstOrFail();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.catalogue')
        ->set('deleteRoleId', $approver->id)
        ->call('deleteRole')
        ->assertHasErrors('role');

    expect(Role::query()->where('name', 'approver')->exists())->toBeTrue();
});

it('blocks deleting a role that has role assignments', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $role = app(RoleDefinitionService::class)->create([
        'name' => 'package-reviewer',
        'permissions' => ['approve:package'],
    ]);
    RoleAssignment::factory()->create([
        'assigned_by_user_id' => $administrator->id,
        'role' => 'package-reviewer',
        'actions' => ['approve:package'],
    ]);

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.catalogue')
        ->set('deleteRoleId', $role->id)
        ->call('deleteRole')
        ->assertHasErrors('role');
});

it('blocks deleting a role assigned to a user', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $role = app(RoleDefinitionService::class)->create([
        'name' => 'package-reviewer',
        'permissions' => ['approve:package'],
    ]);
    User::factory()->create()->assignRole('package-reviewer');

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.catalogue')
        ->set('deleteRoleId', $role->id)
        ->call('deleteRole')
        ->assertHasErrors('role');
});

it('deletes an unused custom role', function () {
    $administrator = User::factory()->instanceAdministrator()->create();
    $role = app(RoleDefinitionService::class)->create([
        'name' => 'package-reviewer',
        'permissions' => ['approve:package'],
    ]);

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.catalogue')
        ->set('deleteRoleId', $role->id)
        ->call('deleteRole')
        ->assertHasNoErrors()
        ->assertRedirect(route('administration.roles', ['deleted' => '1']));

    expect(Role::query()->where('name', 'package-reviewer')->exists())->toBeFalse();
});

it('does not allow regular users to manage role definitions', function () {
    $role = app(RoleDefinitionService::class)->create([
        'name' => 'package-reviewer',
        'permissions' => ['approve:package'],
    ]);

    Livewire::actingAs(User::factory()->create())
        ->test('pages::governance.access.roles.catalogue')
        ->set('roleName', 'package-lead')
        ->call('createRole')
        ->assertForbidden();

    Livewire::actingAs(User::factory()->create())
        ->test('pages::governance.access.roles.catalogue')
        ->set('roleId', $role->id)
        ->call('updateRole')
        ->assertForbidden();

    Livewire::actingAs(User::factory()->create())
        ->test('pages::governance.access.roles.catalogue')
        ->set('deleteRoleId', $role->id)
        ->call('deleteRole')
        ->assertForbidden();
});

it('lists application roles and permissions for the catalogue', function () {
    $administrator = User::factory()->instanceAdministrator()->create();

    $this->actingAs($administrator)
        ->get(route('administration.roles'))
        ->assertSuccessful()
        ->assertSee('Application roles')
        ->assertSee('Permissions')
        ->assertSee('Instance Administrator')
        ->assertSee('approve:package');
});
