@props(['label', 'section', 'icon' => null, 'children' => [], 'route' => null, 'active' => false, 'activePaths' => []])

<div x-data="{ expanded: {{ $active ? 'true' : 'false' }} }" @sidebar-menu-open.window="if ($event.detail !== '{{ $section }}') expanded = false" @sidebar-route-changed.window="if ($event.detail === '{{ $section }}') expanded = true; else if ($event.detail) expanded = false" data-sidebar-section="{{ $section }}" data-sidebar-active-paths="{{ json_encode($activePaths) }}" class="space-y-1">
    <div data-sidebar-section-trigger @class(['flex items-center rounded-md text-sm font-medium transition-colors', 'bg-surface-muted font-semibold text-foreground' => $active, 'text-muted hover:bg-surface-muted hover:text-foreground' => ! $active])>
        <button type="button" @click="const next = ! expanded; if (next) window.dispatchEvent(new CustomEvent('sidebar-menu-open', { detail: '{{ $section }}' })); expanded = next" :aria-expanded="expanded.toString()" aria-controls="sidebar-{{ $section }}-children" class="flex min-w-0 flex-1 items-center gap-3 px-3 py-2 text-left">
            @if ($icon)
                <x-ui.icon :name="$icon" size="4.5" />
            @endif
            <span class="truncate">{{ $label }}</span>
        </button>
        <button type="button" class="mr-1 rounded p-1.5 hover:bg-black/5" @click="const next = ! expanded; if (next) window.dispatchEvent(new CustomEvent('sidebar-menu-open', { detail: '{{ $section }}' })); expanded = next" :aria-expanded="expanded.toString()" aria-controls="sidebar-{{ $section }}-children" aria-label="Toggle {{ $label }} submenu">
            <x-ui.icon name="chevron-down" size="4" class="transition-transform duration-200" x-bind:class="{ 'rotate-180': expanded }" />
        </button>
    </div>
    <div id="sidebar-{{ $section }}-children" x-cloak x-show="expanded" x-transition.opacity class="sidebar-submenu ml-7 space-y-0.5">
        @foreach ($children as $child)
            @php
                $childLabel = is_array($child) ? $child['label'] : $child;
                $childRoute = is_array($child) && isset($child['url']) ? $child['url'] : '#';
                $childActivePaths = is_array($child) ? ($child['active_paths'] ?? []) : [];
                $childActive = is_array($child) && isset($child['active'])
                    ? $child['active']
                    : request()->routeIs($route ?? '') && request()->query('view', 'mapping-workspace') === str()->slug($childLabel);
            @endphp
            <a href="{{ $childRoute }}" wire:navigate data-sidebar-link data-sidebar-active-paths="{{ json_encode($childActivePaths) }}" aria-current="{{ $childActive ? 'page' : 'false' }}" @class(['sidebar-submenu-link block rounded px-3 py-1.5 text-xs transition-colors', 'sidebar-submenu-link-active bg-surface-muted font-semibold text-foreground' => $childActive, 'text-muted hover:bg-surface-muted hover:text-foreground' => ! $childActive])>{{ $childLabel }}</a>
        @endforeach
    </div>
</div>
