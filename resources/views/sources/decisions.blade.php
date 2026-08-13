<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Home', 'url' => route('dashboard')], ['label' => 'Sources', 'url' => route('sources.index')], ['label' => 'Source decisions']]" />
    <div class="mt-7"><livewire:source-decision-review /></div>
</x-app-layout>
