<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Home', 'url' => route('dashboard')], ['label' => 'Sources']]" />
    <x-layout.page-header eyebrow="Evidence and provenance" title="Sources" description="Submit governed Ethiopia source material and review the staged intake record.">
        <x-slot name="actions"><x-ui.button type="button" x-on:click="document.getElementById('submit-source').scrollIntoView()"><x-ui.icon name="plus" size="4" /> Add source</x-ui.button></x-slot>
    </x-layout.page-header>

    <div class="mt-7"><livewire:source-submission-intake /></div>

    @php
        $catalogueSources = [
            ['name' => 'WHO Global Health Expenditure Database', 'type' => 'International dataset', 'publisher' => 'WHO', 'updated' => '12 Aug 2026', 'status' => 'Verified', 'tone' => 'success', 'code' => 'WHO-GHED-2026'],
            ['name' => 'Ethiopia National Health Accounts 2022/23', 'type' => 'Statistical account', 'publisher' => 'Ministry of Health', 'updated' => '08 Aug 2026', 'status' => 'Verified', 'tone' => 'success', 'code' => 'NHA-ETH-2223'],
            ['name' => 'Household Consumption and Expenditure Survey', 'type' => 'Survey', 'publisher' => 'Ethiopian Statistical Service', 'updated' => '06 Aug 2026', 'status' => 'Under review', 'tone' => 'warning', 'code' => 'HCES-2015'],
            ['name' => 'IMF Government Finance Statistics', 'type' => 'International dataset', 'publisher' => 'International Monetary Fund', 'updated' => '01 Aug 2026', 'status' => 'Verified', 'tone' => 'success', 'code' => 'IMF-GFS-2026'],
        ];
    @endphp

    <x-ui.panel class="mt-6" title="Reference catalogue" description="Existing catalogue records remain available while submitted sources move through intake and staging.">
        <x-data.table class="hidden rounded-none border-0 md:block">
            <table class="min-w-full divide-y divide-border text-left">
                <caption class="sr-only">Reference source catalogue</caption>
                <thead class="bg-surface-muted"><tr><th scope="col" class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-muted sm:px-6">Source</th><th scope="col" class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-muted">Type</th><th scope="col" class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-muted">Last updated</th><th scope="col" class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-muted">Status</th></tr></thead>
                <tbody class="divide-y divide-border">
                    @foreach ($catalogueSources as $source)
                        <tr><td class="px-5 py-4 sm:px-6"><p class="text-sm font-semibold text-foreground">{{ $source['name'] }}</p><p class="mt-1 text-xs text-muted">{{ $source['publisher'] }} · {{ $source['code'] }}</p></td><td class="px-5 py-4 text-sm text-muted">{{ $source['type'] }}</td><td class="px-5 py-4 text-sm text-muted">{{ $source['updated'] }}</td><td class="px-5 py-4"><x-ui.badge :variant="$source['tone']">{{ $source['status'] }}</x-ui.badge></td></tr>
                    @endforeach
                </tbody>
            </table>
        </x-data.table>
        <div class="space-y-4 md:hidden">
            @foreach ($catalogueSources as $source)
                <article class="border-b border-border pb-4 last:border-0 last:pb-0"><div class="flex items-start justify-between gap-3"><div><h2 class="text-sm font-semibold text-foreground">{{ $source['name'] }}</h2><p class="mt-1 text-xs text-muted">{{ $source['publisher'] }}</p></div><x-ui.badge :variant="$source['tone']">{{ $source['status'] }}</x-ui.badge></div><p class="mt-3 text-xs text-muted">{{ $source['type'] }} · {{ $source['updated'] }} · {{ $source['code'] }}</p></article>
            @endforeach
        </div>
    </x-ui.panel>
</x-app-layout>
