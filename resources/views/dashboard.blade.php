<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Overview'], ['label' => 'Home']]" />
    <x-layout.page-header eyebrow="Ethiopia Health Financing Hub" title="Home" description="A clear view of the current release, data quality, and work that needs attention.">
        <x-slot name="actions"><x-ui.button variant="secondary"><x-ui.icon name="download" size="4" /> Export summary</x-ui.button></x-slot>
    </x-layout.page-header>

    <div class="mt-7 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-data.metric-card label="Current release" value="2026.2" change="Published 12 Aug 2026" />
        <x-data.metric-card label="Sources in catalogue" value="128" change="24 verified this cycle" />
        <x-data.metric-card label="Quality coverage" value="86%" change="Up 4% from last release" />
        <x-data.metric-card label="Open review items" value="12" change="3 require action this week" />
    </div>

    <div class="mt-7 grid gap-6 xl:grid-cols-[1.4fr_1fr]">
        <x-ui.panel title="Current release summary" description="Statistical release 2026.2 · Published 12 Aug 2026">
            <div class="grid gap-5 sm:grid-cols-3">
                <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Indicators</p><p class="mt-2 text-xl font-semibold text-foreground">42</p><p class="mt-1 text-xs text-muted">Across 5 domains</p></div>
                <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Coverage</p><p class="mt-2 text-xl font-semibold text-foreground">2015–2025</p><p class="mt-1 text-xs text-muted">Annual observations</p></div>
                <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Assurance</p><p class="mt-2"><x-ui.status-indicator status="success" label="Quality assessed" /></p><p class="mt-1 text-xs text-muted">Approved for publication</p></div>
            </div>
            <div class="mt-6 border-t border-border pt-5"><a href="{{ route('hub.placeholder', 'releases') }}" class="inline-flex items-center gap-1.5 text-sm font-semibold text-primary hover:text-primary-strong">View release details <x-ui.icon name="arrow-right" size="4" /></a></div>
        </x-ui.panel>
        <x-ui.panel title="Data-quality summary" description="Across active release inputs">
            <div class="space-y-4">
                @foreach ([['label' => 'Completeness', 'value' => '94%', 'width' => '94%'], ['label' => 'Timeliness', 'value' => '81%', 'width' => '81%'], ['label' => 'Documentation', 'value' => '76%', 'width' => '76%']] as $quality)
                    <div><div class="mb-1.5 flex justify-between text-sm"><span class="text-foreground">{{ $quality['label'] }}</span><span class="font-semibold text-foreground">{{ $quality['value'] }}</span></div><div class="h-1.5 bg-surface-muted">@if ($quality['value'] === '94%')<div class="h-1.5 w-[94%] bg-primary"></div>@elseif ($quality['value'] === '81%')<div class="h-1.5 w-[81%] bg-primary"></div>@else<div class="h-1.5 w-[76%] bg-primary"></div>@endif</div></div>
                @endforeach
            </div>
        </x-ui.panel>
    </div>

    <div class="mt-6 grid gap-6 xl:grid-cols-[1.4fr_1fr]">
        <x-ui.panel title="Recent activity" description="Latest changes across the workspace">
            <div class="divide-y divide-border">
                @foreach ([['title' => 'WHO Global Health Expenditure Database verified', 'meta' => 'Source review · 2 hours ago', 'status' => 'success'], ['title' => 'Release 2026.2 approved for publication', 'meta' => 'Governance · Yesterday', 'status' => 'info'], ['title' => 'National accounts cross-walk updated', 'meta' => 'Cross-walks · 2 days ago', 'status' => 'warning']] as $activity)
                    <div class="flex gap-3 py-4 first:pt-0 last:pb-0">
                        @if ($activity['status'] === 'success')<span class="mt-1.5 size-2 shrink-0 rounded-full bg-success" aria-hidden="true"></span>@elseif ($activity['status'] === 'info')<span class="mt-1.5 size-2 shrink-0 rounded-full bg-info" aria-hidden="true"></span>@else<span class="mt-1.5 size-2 shrink-0 rounded-full bg-warning" aria-hidden="true"></span>@endif
                        <div><p class="text-sm font-medium text-foreground">{{ $activity['title'] }}</p><p class="mt-1 text-xs text-muted">{{ $activity['meta'] }}</p></div>
                    </div>
                @endforeach
            </div>
        </x-ui.panel>
        <x-ui.panel title="Open review items" description="Items assigned to your team">
            <div class="space-y-3"><div class="flex items-center justify-between"><span class="text-sm text-foreground">Source authorizations</span><x-ui.badge variant="warning">5 open</x-ui.badge></div><div class="flex items-center justify-between"><span class="text-sm text-foreground">Disclosure clearances</span><x-ui.badge variant="danger">3 due</x-ui.badge></div><div class="flex items-center justify-between"><span class="text-sm text-foreground">Mapping review</span><x-ui.badge variant="info">4 pending</x-ui.badge></div></div>
            <div class="mt-5 border-t border-border pt-4"><a href="{{ route('hub.placeholder', 'governance') }}" class="inline-flex items-center gap-1.5 text-sm font-semibold text-primary hover:text-primary-strong">Open governance queue <x-ui.icon name="arrow-right" size="4" /></a></div>
        </x-ui.panel>
    </div>
</x-app-layout>
