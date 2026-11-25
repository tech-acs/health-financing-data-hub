<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['execute:tabular-preparation', 'admit:tabular-datasets'] as $name) {
            $permission = Permission::findOrCreate($name, 'web');
            Role::query()->where('name', 'administrator')->where('guard_name', 'web')->first()?->givePermissionTo($permission);
        }
        Role::query()->where('name', 'approver')->where('guard_name', 'web')->first()?->givePermissionTo('admit:tabular-datasets');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->where('guard_name', 'web')->whereIn('name', ['execute:tabular-preparation', 'admit:tabular-datasets'])->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
