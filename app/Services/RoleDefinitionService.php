<?php

namespace App\Services;

use App\Models\RoleAssignment;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class RoleDefinitionService
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): Role
    {
        $role = Role::query()->create([
            'name' => $attributes['name'],
            'guard_name' => 'web',
        ]);

        $role->syncPermissions($attributes['permissions'] ?? []);

        return $role;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Role $role, array $attributes): Role
    {
        $currentName = $role->name;

        throw_if(
            $currentName === 'instance-administrator',
            ValidationException::withMessages(['role' => 'The instance-administrator role cannot be renamed.'])
        );

        $role->update([
            'name' => $attributes['name'],
        ]);

        if ($currentName !== $attributes['name']) {
            RoleAssignment::query()
                ->where('role', $currentName)
                ->update(['role' => $attributes['name']]);
        }

        $role->syncPermissions($attributes['permissions'] ?? []);

        return $role->refresh();
    }

    public function delete(Role $role): void
    {
        $blocked = match (true) {
            in_array($role->name, ['instance-administrator', 'approver'], true) => 'System roles cannot be deleted.',
            RoleAssignment::query()->where('role', $role->name)->exists() => 'The role has role assignments and cannot be deleted.',
            $role->users()->exists() => 'The role is assigned to a user and cannot be deleted.',
            default => null,
        };

        throw_if($blocked !== null, ValidationException::withMessages(['role' => $blocked]));

        $role->delete();
    }
}
