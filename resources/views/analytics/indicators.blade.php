<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Home', 'url' => route('dashboard')], ['label' => 'Analytics & Publication'], ['label' => 'Indicators']]" />
    <div class="mt-7"><livewire:indicator-contract-workspace /></div>
</x-app-layout>
