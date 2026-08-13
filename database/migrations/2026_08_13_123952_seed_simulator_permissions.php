<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        $permissions = ['view simulator', 'create simulator runs', 'cancel simulator runs', 'view modeled results'];

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        Role::findOrCreate('instance-administrator', 'web')->givePermissionTo($permissions);
    }

    public function down(): void
    {
        $permissions = ['view simulator', 'create simulator runs', 'cancel simulator runs', 'view modeled results'];
        Role::findOrCreate('instance-administrator', 'web')->revokePermissionTo($permissions);

        Permission::whereIn('name', $permissions)
            ->where('guard_name', 'web')
            ->get()
            ->each(function (Permission $permission): void {
                if (! $permission->roles()->exists() && ! $permission->users()->exists()) {
                    $permission->delete();
                }
            });
    }
};
