<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Sources', 'url' => route('sources.index')], ['label' => 'Authorization grants']]" />
    <x-layout.page-header eyebrow="Data ingestion governance" title="Source authorization grants" description="Define which Ethiopia sources may be accessed, staged, reviewed, transformed, retained, reused, or published." />

    <div class="mt-7">
        <livewire:source-authorization-grants />
    </div>
</x-app-layout>
