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
        Permission::findOrCreate('review indicator contracts', 'web');
        Permission::findOrCreate('register reference inputs', 'web');
        Permission::findOrCreate('approve:indicator', 'web');
        Permission::findOrCreate('approve:reference', 'web');

        Role::findOrCreate('instance-administrator', 'web')->givePermissionTo(['review indicator contracts', 'register reference inputs', 'approve:indicator', 'approve:reference']);
        Role::findOrCreate('approver', 'web')->givePermissionTo(['review indicator contracts', 'register reference inputs', 'approve:indicator', 'approve:reference']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['instance-administrator', 'approver'] as $roleName) {
            $role = Role::findByName($roleName, 'web');
            $role->revokePermissionTo(['review indicator contracts', 'register reference inputs', 'approve:indicator', 'approve:reference']);
        }

        Permission::whereIn('name', ['review indicator contracts', 'register reference inputs', 'approve:indicator', 'approve:reference'])->where('guard_name', 'web')->delete();
    }
};
