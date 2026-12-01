<?php

use Livewire\Component;

new class extends Component {};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data processing'], ['label' => 'Built-in pipelines']]" />
    <x-layout.page-header eyebrow="Data processing" title="Built-in pipelines" description="Prepare pinned Data lake versions and inspect past runs. Collection never starts processing automatically." />
    <p class="text-sm text-muted">Data lake preserves source files. Data processing prepares selected versions for warehouse admission.</p>
    <x-ui.panel title="Tabular dataset preparation" description="Standardize a CSV or XLSX and submit its candidate for independent warehouse review.">
        <x-ui.button :href="route('processing.tabular.index')" variant="secondary">Tabular dataset preparation</x-ui.button>
    </x-ui.panel>
    <x-ui.panel title="Geographic roll-up" description="Aggregate one authorized lake dataset to selected geography levels in a single run. Each contracted output has its own warehouse admission decision.">
        <x-ui.button :href="route('processing.geography.index')" variant="secondary">Geographic roll-up</x-ui.button>
    </x-ui.panel>
    <x-ui.panel title="HAPT handoff" description="Prepare expenditure rows from a pinned lake original for independent warehouse admission. Export a source register and expenditure workbook from the admitted dataset.">
        <x-ui.button :href="route('processing.hapt.index')" variant="secondary">HAPT handoff</x-ui.button>
    </x-ui.panel>
    @can('manage:ingestion-pipelines')
        <p class="text-sm text-muted">Need a custom multi-input transformation? <a class="text-primary underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" href="{{ route('processing.workflows.index') }}">Advanced processing workflows</a> remain available to managers.</p>
    @endcan
</div>
