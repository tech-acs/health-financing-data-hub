<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Simulator'], ['label' => 'Scenario workspace']]" />
    <x-layout.page-header eyebrow="Simulator" title="Scenario workspace" description="Pin an approved Ethiopia release as a baseline and submit a reproducible asynchronous scenario run." />
    <livewire:simulator-workspace />
</x-app-layout>
