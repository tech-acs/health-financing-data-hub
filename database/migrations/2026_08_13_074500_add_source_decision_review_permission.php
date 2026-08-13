<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        Permission::findOrCreate('review source decisions', 'web');
        Role::findOrCreate('instance-administrator', 'web')->givePermissionTo('review source decisions');
        Role::findOrCreate('approver', 'web')->givePermissionTo('review source decisions');
    }

    public function down(): void
    {
        Role::whereIn('name', ['instance-administrator', 'approver'])->where('guard_name', 'web')->get()->each(function (Role $role): void {
            $role->revokePermissionTo('review source decisions');
        });
        Permission::where('name', 'review source decisions')->where('guard_name', 'web')->delete();
    }
};
