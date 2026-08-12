<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $permissions = [
            'manage roles',
            'approve:source',
            'approve:mapping',
            'approve:review',
            'approve:package',
        ];

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        Role::findOrCreate('instance-administrator', 'web')
            ->syncPermissions(['manage roles']);
        Role::findOrCreate('approver', 'web')
            ->syncPermissions(array_filter($permissions, fn (string $permission): bool => str_starts_with($permission, 'approve:')));
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Role::whereIn('name', ['instance-administrator', 'approver'])
            ->where('guard_name', 'web')
            ->get()
            ->each(function (Role $role): void {
                if (! $role->users()->exists()) {
                    $role->delete();
                }
            });

        Permission::whereIn('name', [
            'manage roles',
            'approve:source',
            'approve:mapping',
            'approve:review',
            'approve:package',
        ])->where('guard_name', 'web')->get()->each(function (Permission $permission): void {
            if (! $permission->roles()->exists() && ! $permission->users()->exists()) {
                $permission->delete();
            }
        });
    }
};
