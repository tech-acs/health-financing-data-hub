<?php

use App\Models\Role;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Services\RoleDefinitionService;
use Livewire\Livewire;

it('lets an administrator create a role with permissions through Livewire', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.catalogue')
        ->set('roleName', 'package-reviewer')
        ->set('roleDescription', 'Reviews release packages.')
        ->set('selectedPermissions', ['approve:package', 'review:release-packages'])
        ->call('createRole')
        ->assertHasNoErrors()
        ->assertRedirect(route('administration.roles', ['created' => '1']));

    $role = Role::query()->where('name', 'package-reviewer')->firstOrFail();

    expect($role->guard_name)->toBe('web')
        ->and($role->description)->toBe('Reviews release packages.')
        ->and($role->permissions->pluck('name')->all())->toEqualCanonicalizing(['approve:package', 'review:release-packages']);
});

it('rejects a duplicate role name', function () {
    $administrator = User::factory()->administrator()->create();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.catalogue')
        ->set('roleName', 'approver')
        ->call('createRole')
        ->assertHasErrors('roleName');
});

it('lets an administrator rename a role and sync its permissions and assignments', function () {
    $administrator = User::factory()->administrator()->create();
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
        ->set('selectedPermissions', ['approve:package', 'review:release-packages'])
        ->call('updateRole')
        ->assertHasNoErrors()
        ->assertRedirect(route('administration.roles', ['updated' => '1']));

    expect(Role::query()->where('name', 'package-lead')->exists())->toBeTrue()
        ->and(Role::query()->where('name', 'package-reviewer')->exists())->toBeFalse()
        ->and(RoleAssignment::query()->first()->role)->toBe('package-lead')
        ->and(Role::query()->where('name', 'package-lead')->firstOrFail()->permissions->pluck('name')->all())
        ->toEqualCanonicalizing(['approve:package', 'review:release-packages']);
});

it('blocks renaming the administrator role', function () {
    $administrator = User::factory()->administrator()->create();
    $role = Role::query()->where('name', 'administrator')->firstOrFail();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.catalogue')
        ->set('roleId', $role->id)
        ->set('roleName', 'super-admin')
        ->call('updateRole')
        ->assertHasErrors('role');
});

it('blocks deleting only the administrator role', function () {
    $administrator = User::factory()->administrator()->create();
    $administratorRole = Role::query()->where('name', 'administrator')->firstOrFail();

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.catalogue')
        ->set('deleteRoleId', $administratorRole->id)
        ->call('deleteRole')
        ->assertHasErrors('role');

    expect(Role::query()->where('name', 'administrator')->exists())->toBeTrue();
});

it('blocks deleting a role that has role assignments', function () {
    $administrator = User::factory()->administrator()->create();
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
    $administrator = User::factory()->administrator()->create();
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
    $administrator = User::factory()->administrator()->create();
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
    $administrator = User::factory()->administrator()->create();

    $this->actingAs($administrator)
        ->get(route('administration.roles'))
        ->assertSuccessful()
        ->assertSee('Application roles')
        ->assertSee('Permission sections')
        ->assertSee('Administrator')
        ->assertSee('Approve: 9')
        ->assertSee('High impact')
        ->assertDontSee('approve:package');

    Livewire::actingAs($administrator)
        ->test('pages::governance.access.roles.catalogue')
        ->call('toggleRoleDetails', Role::query()->where('name', 'administrator')->value('id'))
        ->assertSee('approve:package');
});
