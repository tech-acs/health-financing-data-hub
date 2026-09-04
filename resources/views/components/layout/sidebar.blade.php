<aside class="flex h-screen min-h-0 w-72 shrink-0 flex-col overflow-hidden border-r border-border bg-surface" aria-label="Primary navigation">
    <div class="flex h-16 shrink-0 items-center border-b border-border px-6">
        <a href="{{ route('dashboard', [], false) }}" wire:navigate class="flex items-center gap-3" aria-label="Health Financing Data Hub home">
            <x-application-mark class="size-10" />
            <span class="text-sm font-semibold leading-tight tracking-tight text-foreground">Health Financing<br><span class="font-normal text-muted">Data Hub</span></span>
        </a>
    </div>
    <div data-sidebar-scroll class="sidebar-scrollbar min-h-0 flex-1 overflow-y-auto px-3 py-5" wire:navigate:scroll>
        <nav>
            <a href="{{ route('dashboard', [], false) }}" wire:navigate wire:current.exact="bg-surface-muted font-semibold text-foreground" class="mb-5 flex items-center gap-3 rounded-md px-3 py-2 text-sm font-medium text-muted transition-colors hover:bg-surface-muted hover:text-foreground">
                <x-ui.icon name="home" size="4.5" />Overview
            </a>
            @foreach ($modules as $module)
                <section class="mb-5 last:mb-0" aria-labelledby="module-{{ str()->slug($module['label']) }}">
                    <div class="mb-2 px-3 text-[10px] font-bold uppercase tracking-[0.14em] text-muted" id="module-{{ str()->slug($module['label']) }}">
                        <span>{{ $module['label'] }}</span>
                    </div>
                    <div class="space-y-1">
                    @foreach ($module['items'] as $item)
                @if (isset($item['route']) && ! isset($item['children']))
                    <a href="{{ route($item['route'], [], false) }}" wire:navigate wire:current.exact="bg-surface-muted font-semibold text-foreground" class="flex items-center gap-3 rounded-md px-3 py-2 text-sm font-medium text-muted transition-colors hover:bg-surface-muted hover:text-foreground">
                        <x-ui.icon :name="$item['icon']" size="4.5" />{{ $item['label'] }}
                    </a>
                @else
                    <x-layout.sidebar-collapsible :label="$item['label']" :section="$item['section']" :icon="$item['icon'] ?? null" :children="$item['children']" :route="$item['route'] ?? null" :active="$item['active'] ?? false" :active-paths="$item['active_paths'] ?? []" />
                @endif
                    @endforeach
                    </div>
                </section>
            @endforeach
        </nav>
        @if ($canViewApprovalInbox || $canViewGovernanceAudit)
            <p class="mt-5 px-3 pb-2 text-[10px] font-bold uppercase tracking-[0.16em] text-muted">Governance</p>
            @if ($canViewApprovalInbox)<a href="{{ route('workspace.governance.approvals', [], false) }}" wire:navigate wire:current.exact="bg-surface-muted font-semibold text-foreground" class="flex items-center gap-3 rounded-md px-3 py-2 text-sm font-medium text-muted transition-colors hover:bg-surface-muted hover:text-foreground"><x-ui.icon name="review" size="4.5" /><span class="truncate">Approval inbox</span></a>@endif
            @if ($canViewGovernanceAudit)<a href="{{ route('workspace.governance.audit', [], false) }}" wire:navigate wire:current.exact="bg-surface-muted font-semibold text-foreground" class="flex items-center gap-3 rounded-md px-3 py-2 text-sm font-medium text-muted transition-colors hover:bg-surface-muted hover:text-foreground"><x-ui.icon name="governance" size="4.5" />Governance audit</a>@endif
        @endif
        @if ($systemGroups !== [])
            <div class="my-5 border-t border-border"></div>
            <p class="px-3 pb-2 text-[10px] font-bold uppercase tracking-[0.16em] text-muted">System</p>
            @foreach ($systemGroups as $group)
                <x-layout.sidebar-collapsible :label="$group['label']" :section="$group['section']" :icon="$group['icon']" :children="$group['children']" :active="$group['active'] ?? false" :active-paths="$group['active_paths'] ?? []" />
            @endforeach
        @endif
    </div>
    <div class="shrink-0 border-t border-border bg-surface-muted px-6 py-4 text-xs text-muted">
        @if ($latestPublishedRelease)
            <div class="flex items-center gap-2 text-success"><span class="size-2 rounded-full bg-success" aria-hidden="true"></span><span class="font-semibold">Latest published release</span></div>
            @if ($canViewReleasePackages)
                <a href="{{ route('workspace.releases.view', ['releaseView' => 'current-package'], false) }}" wire:navigate class="mt-2 block rounded-md text-foreground hover:text-primary-strong focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                    <span class="font-semibold">{{ $latestPublishedRelease->version }}</span>
                    <span class="mt-1 block">Reference period {{ $latestPublishedRelease->reference_period }}</span>
                    <span class="mt-0.5 block text-[11px]">Published {{ $latestPublishedRelease->decided_at?->toFormattedDateString() ?? 'Date unavailable' }}</span>
                </a>
            @else
                <p class="mt-2 text-foreground"><span class="font-semibold">{{ $latestPublishedRelease->version }}</span><span class="mt-1 block">Reference period {{ $latestPublishedRelease->reference_period }}</span><span class="mt-0.5 block text-[11px]">Published {{ $latestPublishedRelease->decided_at?->toFormattedDateString() ?? 'Date unavailable' }}</span></p>
            @endif
        @else
            <div class="flex items-center gap-2 text-warning"><span class="size-2 rounded-full bg-warning" aria-hidden="true"></span><span class="font-semibold">No published release</span></div>
            <p class="mt-2">The first approved package will appear here.</p>
        @endif
    </div>
</aside>
