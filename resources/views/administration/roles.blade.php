<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Administration', 'url' => route('hub.placeholder', 'administration')], ['label' => 'Roles and permissions']]" />
    <x-layout.page-header eyebrow="System governance" title="Roles and permissions" description="Manage Ethiopia-scoped application roles, approval actions, and assignment validity without changing statistical authority." />

    <div class="mt-7">
        <livewire:role-management />
    </div>

    <div class="mt-6">
        <x-ui.panel title="Approval permission check" description="Verify whether an assigned approver may act on a server-registered Ethiopia work item.">
            <livewire:approval-gate />
        </x-ui.panel>
    </div>
</x-app-layout>
