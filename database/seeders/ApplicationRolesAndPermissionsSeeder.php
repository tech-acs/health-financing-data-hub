<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class ApplicationRolesAndPermissionsSeeder extends Seeder
{
    /**
     * Seed the application's roles and permissions.
     */
    public function run(): void
    {
        $administratorPermissions = [
            'execute:tabular-preparation',
            'admit:tabular-datasets',
            'view:exchange-datasets',
            'export:exchange-datasets',
            'manage:roles',
            'view:approval-inbox',
            'view:governance-audit',
            'approve:source',
            'approve:grant',
            'approve:mapping',
            'approve:review',
            'approve:package',
            'manage:source-grants',
            'manage:domain-concepts',
            'manage:reporting-periods',
            'manage:geographies',
            'manage:data-providers',
            'manage:data-sources',
            'manage:ingestion-pipelines',
            'manage:accounting-rounds',
            'view:source-decisions',
            'view:crosswalks',
            'view:sha-accounts',
            'view:indicators',
            'view:release-packages',
            'view:disclosure-clearances',
            'review:source-decisions',
            'review:cross-walks',
            'review:indicator-contracts',
            'register:reference-inputs',
            'approve:indicator',
            'approve:reference',
            'approve:disclosure',
            'approve:report',
            'review:release-packages',
            'review:disclosure-clearances',
            'view:release-outputs',
            'export:release-outputs',
            'view:simulator',
            'create:simulator-runs',
            'cancel:simulator-runs',
            'view:modeled-results',
            'view:executive-policy-dashboard',
            'view:matrix-tables',
            'view:indicator-explorer',
            'view:national-reports',
            'manage:presentation-modules',
            'manage:sdmx-mapping-profiles',
            'view:matrix-audit-lineage',
            'generate:national-reports',
            'submit:national-reports-for-review',
            'publish:national-reports',
            'withdraw:national-reports',
            'view:national-report-history',
            'manage:national-report-templates',
            'manage:ghed-export-profiles',
            'export:ghed-submissions',
        ];

        $approverPermissions = [
            'admit:tabular-datasets',
            'view:exchange-datasets',
            'export:exchange-datasets',
            'view:approval-inbox',
            'approve:source',
            'approve:grant',
            'approve:mapping',
            'approve:review',
            'approve:package',
            'view:source-decisions',
            'view:crosswalks',
            'view:sha-accounts',
            'view:indicators',
            'view:release-packages',
            'view:disclosure-clearances',
            'review:source-decisions',
            'review:cross-walks',
            'review:indicator-contracts',
            'register:reference-inputs',
            'approve:indicator',
            'approve:reference',
            'approve:disclosure',
            'approve:report',
            'review:release-packages',
            'review:disclosure-clearances',
            'view:release-outputs',
            'export:release-outputs',
            'view:executive-policy-dashboard',
            'view:matrix-tables',
            'view:indicator-explorer',
            'view:national-reports',
            'export:ghed-submissions',
            'publish:national-reports',
            'view:national-report-history',
        ];

        foreach (array_unique([...$administratorPermissions, ...$approverPermissions]) as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $administrator = Role::findOrCreate('administrator', 'web');
        $administrator->update(['description' => 'Full system administration and governed access management.']);
        $administrator->syncPermissions($administratorPermissions);

        $approver = Role::findOrCreate('approver', 'web');
        $approver->update(['description' => 'Reviews and approves governed work using the permissions assigned to this role.']);
        $approver->syncPermissions($approverPermissions);

        $analyst = Role::findOrCreate('exchange-analyst', 'web');
        $analyst->update(['description' => 'Discovers and exports permitted Data Exchange datasets.']);
        $analyst->syncPermissions(['view:exchange-datasets', 'export:exchange-datasets']);
    }
}
