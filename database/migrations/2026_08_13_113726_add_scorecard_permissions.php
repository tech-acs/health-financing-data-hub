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
        Permission::findOrCreate('view scorecard', 'web');
        Permission::findOrCreate('export scorecard', 'web');
        Role::findOrCreate('instance-administrator', 'web')->givePermissionTo(['view scorecard', 'export scorecard']);
        Role::findOrCreate('approver', 'web')->givePermissionTo(['view scorecard', 'export scorecard']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['instance-administrator', 'approver'] as $roleName) {
            Role::findByName($roleName, 'web')->revokePermissionTo(['view scorecard', 'export scorecard']);
        }
        Permission::whereIn('name', ['view scorecard', 'export scorecard'])->where('guard_name', 'web')->delete();
    }
};
