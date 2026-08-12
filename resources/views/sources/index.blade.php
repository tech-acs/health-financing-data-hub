@php
    $sources = [
        ['name' => 'WHO Global Health Expenditure Database', 'type' => 'International dataset', 'publisher' => 'WHO', 'updated' => '12 Aug 2026', 'status' => 'Verified', 'tone' => 'success', 'code' => 'WHO-GHED-2026'],
        ['name' => 'Ethiopia National Health Accounts 2022/23', 'type' => 'Statistical account', 'publisher' => 'Ministry of Health', 'updated' => '08 Aug 2026', 'status' => 'Verified', 'tone' => 'success', 'code' => 'NHA-ETH-2223'],
        ['name' => 'Household Consumption and Expenditure Survey', 'type' => 'Survey', 'publisher' => 'Ethiopian Statistical Service', 'updated' => '06 Aug 2026', 'status' => 'Under review', 'tone' => 'warning', 'code' => 'HCES-2015'],
        ['name' => 'IMF Government Finance Statistics', 'type' => 'International dataset', 'publisher' => 'International Monetary Fund', 'updated' => '01 Aug 2026', 'status' => 'Verified', 'tone' => 'success', 'code' => 'IMF-GFS-2026'],
    ];
@endphp
<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Home', 'url' => route('dashboard')], ['label' => 'Sources']]" />
    <x-layout.page-header eyebrow="Evidence and provenance" title="Sources" description="Review the datasets, reports, and evidence that support the Ethiopia health financing knowledge base.">
        <x-slot name="actions"><x-ui.button><x-ui.icon name="plus" size="4" /> Add source</x-ui.button></x-slot>
    </x-layout.page-header>

    <div class="mt-7"><x-ui.alert variant="info" title="Source catalogue in review">Source authorization and provenance workflows are being prepared for the next release.</x-ui.alert></div>
    <x-ui.panel class="mt-6" padding="false">
        <div class="border-b border-border p-5 sm:p-6">
            <x-data.filter-bar>
                <x-data.search-input id="source-search" placeholder="Search sources, publishers, or source IDs" />
                <x-ui.select aria-label="Source type" class="sm:w-48"><option>All source types</option><option>International dataset</option><option>Survey</option><option>Statistical account</option></x-ui.select>
                <x-ui.select aria-label="Source status" class="sm:w-40"><option>All statuses</option><option>Verified</option><option>Under review</option></x-ui.select>
                <x-ui.button variant="secondary">Filter</x-ui.button>
            </x-data.filter-bar>
            <div class="mt-5 flex items-center justify-between"><p class="text-sm text-muted"><span class="font-semibold text-foreground">128</span> sources in catalogue</p><button type="button" class="text-sm font-semibold text-primary hover:text-primary-strong">Reset filters</button></div>
        </div>
        <x-data.table class="hidden rounded-none border-0 md:block">
            <table class="min-w-full divide-y divide-border text-left">
                <caption class="sr-only">Source catalogue</caption>
                <thead class="bg-surface-muted"><tr><th scope="col" class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-muted sm:px-6">Source</th><th scope="col" class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-muted">Type</th><th scope="col" class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-muted">Last updated</th><th scope="col" class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-muted">Status</th><th scope="col" class="px-5 py-3"><span class="sr-only">Actions</span></th></tr></thead>
                <tbody class="divide-y divide-border">
                    @foreach ($sources as $source)
                        <tr class="hover:bg-surface-muted/50"><td class="px-5 py-4 sm:px-6"><p class="text-sm font-semibold text-foreground">{{ $source['name'] }}</p><p class="mt-1 text-xs text-muted">{{ $source['publisher'] }} · {{ $source['code'] }}</p></td><td class="px-5 py-4 text-sm text-muted">{{ $source['type'] }}</td><td class="px-5 py-4 text-sm text-muted">{{ $source['updated'] }}</td><td class="px-5 py-4"><x-ui.badge :variant="$source['tone']"><span class="size-1.5 rounded-full bg-current" aria-hidden="true"></span>{{ $source['status'] }}</x-ui.badge></td><td class="px-5 py-4 text-right"><button type="button" class="text-sm font-semibold text-primary hover:text-primary-strong">View<span class="sr-only"> {{ $source['name'] }}</span></button></td></tr>
                    @endforeach
                </tbody>
            </table>
        </x-data.table>
        <div class="divide-y divide-border md:hidden">
            @foreach ($sources as $source)
                <article class="p-5"><div class="flex items-start justify-between gap-3"><div><h2 class="text-sm font-semibold text-foreground">{{ $source['name'] }}</h2><p class="mt-1 text-xs text-muted">{{ $source['publisher'] }}</p></div><x-ui.badge :variant="$source['tone']">{{ $source['status'] }}</x-ui.badge></div><dl class="mt-4 grid grid-cols-2 gap-3 text-xs"><div><dt class="text-muted">Type</dt><dd class="mt-1 font-medium text-foreground">{{ $source['type'] }}</dd></div><div><dt class="text-muted">Updated</dt><dd class="mt-1 font-medium text-foreground">{{ $source['updated'] }}</dd></div><div><dt class="text-muted">Source ID</dt><dd class="mt-1 font-medium text-foreground">{{ $source['code'] }}</dd></div></dl><button type="button" class="mt-4 inline-flex items-center gap-1.5 text-sm font-semibold text-primary">View source <x-ui.icon name="arrow-right" size="4" /></button></article>
            @endforeach
        </div>
        <div class="border-t border-border p-5 sm:p-6"><x-ui.pagination /></div>
    </x-ui.panel>
</x-app-layout>
