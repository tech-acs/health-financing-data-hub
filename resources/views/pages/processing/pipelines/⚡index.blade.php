<?php

use Livewire\Component;

new class extends Component {};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Data processing'], ['label' => 'Built-in pipelines']]" />
    <x-layout.page-header eyebrow="Data processing" title="Built-in pipelines" description="Choose how to prepare a preserved Data lake version. Each pipeline has its own setup and run history; collecting a dataset never starts processing automatically." />

    <section aria-labelledby="pipeline-options-heading" class="space-y-4">
        <div>
            <h2 id="pipeline-options-heading" class="text-lg font-semibold text-foreground">Choose a pipeline</h2>
            <p class="mt-1 text-sm text-muted">Compare the source each pipeline uses and the result it prepares for review.</p>
        </div>
        <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            <x-ui.card class="flex h-full flex-col gap-5">
                <div class="space-y-2">
                    <h3 class="text-base font-semibold text-foreground">Pass-through</h3>
                    <p class="text-sm leading-6 text-muted">No processing or transformation. Validate an already-ready CSV and admit its unchanged rows to the warehouse.</p>
                </div>
                <dl class="grid gap-3 border-t border-border pt-4 text-sm">
                    <div><dt class="text-xs font-semibold uppercase tracking-wide text-muted">Input</dt><dd class="mt-1 text-foreground">Authorized CSV lake version</dd></div>
                    <div><dt class="text-xs font-semibold uppercase tracking-wide text-muted">Outcome</dt><dd class="mt-1 text-foreground">Unchanged fields and values in an admitted warehouse version</dd></div>
                </dl>
                <div class="mt-auto pt-1"><x-ui.button :href="route('processing.pass-through.index')" variant="secondary">View pass-through pipeline</x-ui.button></div>
            </x-ui.card>
            <x-ui.card class="flex h-full flex-col gap-5">
                <div class="space-y-2">
                    <h3 class="text-base font-semibold text-foreground">Tabular dataset preparation</h3>
                    <p class="text-sm leading-6 text-muted">Select columns and types to turn a source table into a standardized dataset.</p>
                </div>
                <dl class="grid gap-3 border-t border-border pt-4 text-sm">
                    <div><dt class="text-xs font-semibold uppercase tracking-wide text-muted">Input</dt><dd class="mt-1 text-foreground">CSV, XLS, or XLSX lake version</dd></div>
                    <div><dt class="text-xs font-semibold uppercase tracking-wide text-muted">Outcome</dt><dd class="mt-1 text-foreground">Table for warehouse review</dd></div>
                </dl>
                <div class="mt-auto pt-1"><x-ui.button :href="route('processing.tabular.index')" variant="secondary">View tabular pipeline</x-ui.button></div>
            </x-ui.card>

            <x-ui.card class="flex h-full flex-col gap-5">
                <div class="space-y-2">
                    <h3 class="text-base font-semibold text-foreground">Geographic roll-up</h3>
                    <p class="text-sm leading-6 text-muted">Aggregate data to one or more selected geography levels.</p>
                </div>
                <dl class="grid gap-3 border-t border-border pt-4 text-sm">
                    <div><dt class="text-xs font-semibold uppercase tracking-wide text-muted">Input</dt><dd class="mt-1 text-foreground">Authorized lake version</dd></div>
                    <div><dt class="text-xs font-semibold uppercase tracking-wide text-muted">Outcome</dt><dd class="mt-1 text-foreground">Geographic outputs for warehouse review</dd></div>
                </dl>
                <div class="mt-auto pt-1"><x-ui.button :href="route('processing.geography.index')" variant="secondary">View geographic pipeline</x-ui.button></div>
            </x-ui.card>

            <x-ui.card class="flex h-full flex-col gap-5">
                <div class="space-y-2">
                    <h3 class="text-base font-semibold text-foreground">HAPT handoff</h3>
                    <p class="text-sm leading-6 text-muted">Prepare expenditure rows for a guide-based handoff. Nothing is sent to HAPT automatically.</p>
                </div>
                <dl class="grid gap-3 border-t border-border pt-4 text-sm">
                    <div><dt class="text-xs font-semibold uppercase tracking-wide text-muted">Input</dt><dd class="mt-1 text-foreground">Pinned lake original</dd></div>
                    <div><dt class="text-xs font-semibold uppercase tracking-wide text-muted">Outcome</dt><dd class="mt-1 text-foreground">Expenditure dataset for warehouse review</dd></div>
                </dl>
                <div class="mt-auto pt-1"><x-ui.button :href="route('processing.hapt.index')" variant="secondary">View HAPT pipeline</x-ui.button></div>
            </x-ui.card>
        </div>
    </section>
    @can('manage:ingestion-pipelines')
        <aside class="border-t border-border pt-5">
            <p class="text-sm text-muted">Need a custom multi-input transformation? <a class="font-medium text-primary underline underline-offset-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" href="{{ route('processing.workflows.index') }}">Advanced processing workflows</a> are available to managers.</p>
        </aside>
    @endcan
</div>
