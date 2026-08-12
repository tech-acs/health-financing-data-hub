<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Home', 'url' => route('dashboard')], ['label' => $title]]" />
    <x-layout.page-header eyebrow="Workspace area" :title="$title" description="This area is reserved for the Ethiopia Health Financing Data Hub workspace. Its workflows will be introduced in a later release." />
    <div class="mt-8"><x-ui.empty-state title="Workspace in preparation" description="The visual foundation is ready. Domain workflows, permissions, and data services will be connected here next." /></div>
</x-app-layout>
