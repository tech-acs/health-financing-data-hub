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
        $permission = Permission::findOrCreate('manage source grants', 'web');
        Role::findOrCreate('instance-administrator', 'web')->givePermissionTo($permission);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $permission = Permission::where('name', 'manage source grants')->where('guard_name', 'web')->first();

        if ($permission) {
            Role::where('name', 'instance-administrator')->where('guard_name', 'web')->get()->each->revokePermissionTo($permission);

            if (! $permission->roles()->exists() && ! $permission->users()->exists()) {
                $permission->delete();
            }
        }
    }
};
