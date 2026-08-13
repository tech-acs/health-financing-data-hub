<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Home', 'url' => route('dashboard')], ['label' => 'Analytics & Publication'], ['label' => 'Scorecard']]" />
    <div class="mt-7"><livewire:scorecard-workspace /></div>
</x-app-layout>
