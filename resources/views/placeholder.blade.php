<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Overview', 'url' => route('dashboard')], ['label' => $title]]" />
    <x-layout.page-header eyebrow="Workspace area" :title="$title" :description="$description" />
    <div class="mt-8">
        <x-ui.panel :title="$panel_title" :description="$panel_description">
            <x-ui.empty-state :title="$empty_title" :description="$empty_description" icon="sources" />
        </x-ui.panel>
    </div>
</x-app-layout>
