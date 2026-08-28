<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class ApplicationRolesAndPermissionsSeeder extends Seeder
{
    /**
     * Seed the application's roles and permissions.
     */
    public function run(): void
    {
        $instanceAdministratorPermissions = [
            'manage roles',
            'view approval inbox',
            'view governance audit',
            'approve:source',
            'approve:grant',
            'approve:mapping',
            'approve:review',
            'approve:package',
            'manage source grants',
            'manage domain concepts',
            'manage reporting periods',
            'manage geographies',
            'manage data providers',
            'manage data sources',
            'manage ingestion pipelines',
            'manage accounting rounds',
            'view source decisions',
            'view crosswalks',
            'view SHA accounts',
            'view indicators',
            'view release packages',
            'view disclosure clearances',
            'review source decisions',
            'review cross-walks',
            'review indicator contracts',
            'register reference inputs',
            'approve:indicator',
            'approve:reference',
            'approve:disclosure',
            'review release packages',
            'review disclosure clearances',
            'view release outputs',
            'export release outputs',
            'view simulator',
            'create simulator runs',
            'cancel simulator runs',
            'view modeled results',
        ];

        $approverPermissions = [
            'view approval inbox',
            'approve:source',
            'approve:grant',
            'approve:mapping',
            'approve:review',
            'approve:package',
            'view source decisions',
            'view crosswalks',
            'view SHA accounts',
            'view indicators',
            'view release packages',
            'view disclosure clearances',
            'review source decisions',
            'review cross-walks',
            'review indicator contracts',
            'register reference inputs',
            'approve:indicator',
            'approve:reference',
            'approve:disclosure',
            'review release packages',
            'review disclosure clearances',
            'view release outputs',
            'export release outputs',
        ];

        foreach (array_unique([...$instanceAdministratorPermissions, ...$approverPermissions]) as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Role::findOrCreate('instance-administrator', 'web')->syncPermissions($instanceAdministratorPermissions);
        Role::findOrCreate('approver', 'web')->syncPermissions($approverPermissions);
    }
}
