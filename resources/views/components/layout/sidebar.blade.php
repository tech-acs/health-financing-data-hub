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
                @if (isset($item['children']))
                    <x-layout.sidebar-collapsible :label="$item['label']" :section="$item['section']" :icon="$item['icon']" :children="$item['children']" :active="$item['active']" :active-paths="$item['active_paths']" />
                @elseif ($item['unavailable'] ?? false)
                    <span class="flex items-center gap-3 rounded-md px-3 py-2 text-sm font-medium text-muted">
                        <x-ui.icon :name="$item['icon']" size="4.5" />{{ $item['label'] }} <span class="text-xs">Unavailable</span>
                    </span>
                @else
                    <a href="{{ $item['url'] }}" wire:navigate data-sidebar-direct-link data-sidebar-active-paths='@json($item['active_paths'])' aria-current="{{ $item['active'] ? 'page' : 'false' }}" class="flex items-center gap-3 rounded-md px-3 py-2 text-sm font-medium transition-colors hover:bg-surface-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary {{ $item['active'] ? 'bg-surface-muted font-semibold text-foreground' : 'text-muted' }}">
                        <x-ui.icon :name="$item['icon']" size="4.5" />{{ $item['label'] }}
                    </a>
                @endif
                    @endforeach
                    </div>
                </section>
            @endforeach
        </nav>
        @if ($systemGroups !== [])
            <div class="my-5 border-t border-border"></div>
            <p class="px-3 pb-2 text-[10px] font-bold uppercase tracking-[0.16em] text-muted">System</p>
            @foreach ($systemGroups as $group)
                <x-layout.sidebar-collapsible :label="$group['label']" :section="$group['section']" :icon="$group['icon']" :children="$group['children']" :active="$group['active'] ?? false" :active-paths="$group['active_paths'] ?? []" />
            @endforeach
        @endif
    </div>
</aside>
