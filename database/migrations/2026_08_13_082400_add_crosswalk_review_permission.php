<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        Permission::findOrCreate('review cross-walks', 'web');
        Role::findOrCreate('instance-administrator', 'web')->givePermissionTo('review cross-walks');
        Role::findOrCreate('approver', 'web')->givePermissionTo('review cross-walks');
    }

    public function down(): void
    {
        Role::whereIn('name', ['instance-administrator', 'approver'])->where('guard_name', 'web')->get()->each(function (Role $role): void {
            $role->revokePermissionTo('review cross-walks');
        });
        Permission::where('name', 'review cross-walks')->where('guard_name', 'web')->delete();
    }
};
