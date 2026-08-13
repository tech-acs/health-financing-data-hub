<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Home', 'url' => route('dashboard')], ['label' => 'Sources']]" />
    <div class="mt-7">
        <livewire:source-submission-intake />
    </div>
</x-app-layout>
