<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Overview'], ['label' => 'Home']]" />
    <x-layout.page-header eyebrow="Health Financing Data Hub" title="Home" description="A clear view of the current release, data quality, and work that needs attention.">
        <x-slot name="actions"><x-ui.button variant="secondary"><x-ui.icon name="download" size="4" /> Export summary</x-ui.button></x-slot>
    </x-layout.page-header>

    <div class="mt-7 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-data.metric-card label="Current release" :value="$currentRelease?->version ?? 'Not published'" :change="$currentRelease ? 'Updated '.$currentRelease->updated_at?->toFormattedDateString() : 'No approved current package'" />
        <x-data.metric-card label="Source datasets in catalogue" :value="(string) $sourceCount" :change="$verifiedSourceCount.' staged and verified'" />
        <x-data.metric-card label="Quality coverage" :value="$qualityCoverage.'%'" change="Derived indicators passing quality checks" />
        <x-data.metric-card label="Open review items" :value="(string) $openReviewCount" change="Across active review queues" />
    </div>

    <div class="mt-7 grid gap-6 xl:grid-cols-[1.4fr_1fr]">
        <x-ui.panel title="Current release summary" :description="$currentRelease ? 'Statistical release '.$currentRelease->version.' · Updated '.$currentRelease->updated_at?->toFormattedDateString() : 'No approved current statistical release'">
            <div class="grid gap-5 sm:grid-cols-3">
                <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Indicators</p><p class="mt-2 text-xl font-semibold text-foreground">{{ $currentReleaseIndicatorCount }}</p><p class="mt-1 text-xs text-muted">Included in current release</p></div>
                <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Coverage</p><p class="mt-2 text-xl font-semibold text-foreground">{{ $currentRelease?->reference_period ?? '—' }}</p><p class="mt-1 text-xs text-muted">Reference period</p></div>
                <div><p class="text-xs font-semibold uppercase tracking-wider text-muted">Assurance</p><p class="mt-2"><x-ui.status-indicator :status="$currentRelease ? 'success' : 'warning'" :label="$currentRelease ? 'Approved current release' : 'Release required'" /></p><p class="mt-1 text-xs text-muted">{{ $currentRelease ? 'Ready for governed use' : 'Assemble and approve a package' }}</p></div>
            </div>
            <div class="mt-6 border-t border-border pt-5"><a href="{{ route('workspace.releases.index') }}" class="inline-flex items-center gap-1.5 text-sm font-semibold text-primary hover:text-primary-strong">View release details <x-ui.icon name="arrow-right" size="4" /></a></div>
        </x-ui.panel>
        <x-ui.panel title="Data-quality summary" description="Across active release inputs">
            <div class="space-y-4">
                @foreach ([['label' => 'Quality pass rate', 'value' => $qualityCoverage], ['label' => 'Source-dataset staging', 'value' => $sourceCount > 0 ? (int) round(($verifiedSourceCount / $sourceCount) * 100) : 0], ['label' => 'Release readiness', 'value' => $currentRelease ? 100 : 0]] as $quality)
                    <div><div class="mb-1.5 flex justify-between text-sm"><span class="text-foreground">{{ $quality['label'] }}</span><span class="font-semibold text-foreground">{{ $quality['value'] }}%</span></div><progress max="100" value="{{ $quality['value'] }}" aria-label="{{ $quality['label'] }}" class="h-1.5 w-full accent-primary"></progress></div>
                @endforeach
            </div>
        </x-ui.panel>
    </div>

    <div class="mt-6 grid gap-6 xl:grid-cols-[1.4fr_1fr]">
        <x-ui.panel title="Recent activity" description="Latest changes across the workspace">
            <div class="divide-y divide-border">
                @forelse ($activities as $activity)
                    <div class="flex gap-3 py-4 first:pt-0 last:pb-0">
                        @if ($activity['status'] === 'success')<span class="mt-1.5 size-2 shrink-0 rounded-full bg-success" aria-hidden="true"></span>@elseif ($activity['status'] === 'info')<span class="mt-1.5 size-2 shrink-0 rounded-full bg-info" aria-hidden="true"></span>@else<span class="mt-1.5 size-2 shrink-0 rounded-full bg-warning" aria-hidden="true"></span>@endif
                        <div><p class="text-sm font-medium text-foreground">{{ $activity['title'] }}</p><p class="mt-1 text-xs text-muted">{{ $activity['meta'] }}</p></div>
                    </div>
                @empty
                    <x-ui.empty-state title="No authorization activity yet" description="Recent approval decisions and audit events will appear here." icon="governance" />
                @endforelse
            </div>
        </x-ui.panel>
        <x-ui.panel title="My work" description="Items connected to your account and current review responsibilities">
            <div class="space-y-3">@foreach ($myWork as $item)<a href="{{ $item['url'] }}" wire:navigate class="-mx-2 flex items-center justify-between gap-3 rounded-md px-2 py-2 hover:bg-surface-muted"><span class="text-sm text-foreground">{{ $item['label'] }}</span><x-ui.badge :variant="$item['variant']">{{ $item['count'] }} open</x-ui.badge></a>@endforeach</div>
            <div class="mt-5 border-t border-border pt-4"><a href="{{ route('workspace.governance.disclosure-clearances') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm font-semibold text-primary hover:text-primary-strong">View team queues <x-ui.icon name="arrow-right" size="4" /></a></div>
        </x-ui.panel>
    </div>
</x-app-layout>
