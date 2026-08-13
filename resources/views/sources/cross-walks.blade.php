<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Home', 'url' => route('dashboard')], ['label' => 'Sources', 'url' => route('sources.index')], ['label' => 'Cross-walk review']]" />
    <div class="mt-7"><livewire:cross-walk-review /></div>
</x-app-layout>
