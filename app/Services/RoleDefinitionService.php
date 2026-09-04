<?php

namespace App\Services;

use App\Models\AuthorizationEvent;
use App\Models\Role;
use App\Models\RoleAssignment;
use Illuminate\Validation\ValidationException;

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
            'description' => $attributes['description'] ?? null,
        ]);

        $role->syncPermissions($attributes['permissions'] ?? []);
        $this->recordRoleEvent($role, 'role_created');

        return $role;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Role $role, array $attributes): Role
    {
        $currentName = $role->name;

        throw_if(
            $currentName === 'administrator',
            ValidationException::withMessages(['role' => 'The administrator role cannot be modified.'])
        );

        $role->update([
            'name' => $attributes['name'],
            'description' => $attributes['description'] ?? null,
        ]);

        if ($currentName !== $attributes['name']) {
            RoleAssignment::query()
                ->where('role', $currentName)
                ->update(['role' => $attributes['name']]);
        }

        $role->syncPermissions($attributes['permissions'] ?? []);
        $this->recordRoleEvent($role, 'role_updated');

        return $role->refresh();
    }

    public function delete(Role $role): void
    {
        $blocked = match (true) {
            $role->name === 'administrator' => 'The administrator role cannot be deleted.',
            RoleAssignment::query()->where('role', $role->name)->exists() => 'The role has role assignments and cannot be deleted.',
            $role->users()->exists() => 'The role is assigned to a user and cannot be deleted.',
            default => null,
        };

        throw_if($blocked !== null, ValidationException::withMessages(['role' => $blocked]));

        $roleName = $role->name;
        $role->delete();

        AuthorizationEvent::create([
            'event_type' => 'role_deleted',
            'actor_user_id' => auth()->id(),
            'country_code' => config('health_financing.instance.country_code'),
            'role' => $roleName,
            'reason' => 'Role definition deleted.',
        ]);
    }

    private function recordRoleEvent(Role $role, string $eventType): void
    {
        AuthorizationEvent::create([
            'event_type' => $eventType,
            'actor_user_id' => auth()->id(),
            'country_code' => config('health_financing.instance.country_code'),
            'role' => $role->name,
            'reason' => 'Role definition changed.',
        ]);
    }
}
