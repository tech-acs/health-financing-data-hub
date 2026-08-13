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
        Permission::findOrCreate('review release packages', 'web');
        Role::findOrCreate('instance-administrator', 'web')->givePermissionTo('review release packages');
        Role::findOrCreate('approver', 'web')->givePermissionTo('review release packages');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['instance-administrator', 'approver'] as $roleName) {
            Role::findByName($roleName, 'web')->revokePermissionTo('review release packages');
        }
        Permission::where('name', 'review release packages')->where('guard_name', 'web')->delete();
    }
};
