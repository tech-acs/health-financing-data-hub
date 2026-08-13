<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Home', 'url' => route('dashboard')], ['label' => 'Analytics & Publication'], ['label' => 'Releases']]" />
    <div class="mt-7"><livewire:statistical-release-package-workspace /></div>
</x-app-layout>
