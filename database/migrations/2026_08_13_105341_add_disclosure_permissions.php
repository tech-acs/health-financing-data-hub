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
        Permission::findOrCreate('review disclosure clearances', 'web');
        Role::findOrCreate('instance-administrator', 'web')->givePermissionTo('review disclosure clearances');
        Role::findOrCreate('approver', 'web')->givePermissionTo('review disclosure clearances');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['instance-administrator', 'approver'] as $roleName) {
            Role::findByName($roleName, 'web')->revokePermissionTo('review disclosure clearances');
        }
        Permission::where('name', 'review disclosure clearances')->where('guard_name', 'web')->delete();
    }
};
