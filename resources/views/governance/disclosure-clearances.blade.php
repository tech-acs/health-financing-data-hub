<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Home', 'url' => route('dashboard')], ['label' => 'Analytics & Publication'], ['label' => 'Governance'], ['label' => 'Disclosure clearances']]" />
    <div class="mt-7"><livewire:disclosure-clearance-workspace /></div>
</x-app-layout>
