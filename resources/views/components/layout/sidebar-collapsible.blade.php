@props(['label', 'section', 'icon' => null, 'children' => [], 'route' => null])

@php
    $childIsActive = function (array|string $child): bool {
        if (! is_array($child) || ! isset($child['route'])) {
            return false;
        }
        $activeRoute = collect($child['active_routes'] ?? [$child['route']])
            ->first(fn (string $route): bool => request()->routeIs($route));

        if ($activeRoute === null) {
            return false;
        }

        $parameter = array_key_first($child['params'] ?? []);

        return $parameter === null
            || $activeRoute !== $child['route']
            || request()->route($parameter) === $child['params'][$parameter];
    };
    $childRouteActive = collect($children)->contains($childIsActive);
    $sectionActive = ($route !== null && request()->routeIs($route)) || $childRouteActive;
    $sectionPaths = collect($children)
        ->filter(fn (array|string $child): bool => is_array($child) && isset($child['route']))
        ->flatMap(fn (array $child): array => array_map(
            fn (string $activeRoute): string => route($activeRoute, $activeRoute === $child['route'] ? ($child['params'] ?? []) : [], false),
            $child['active_routes'] ?? [$child['route']],
        ))
        ->when($route !== null, fn ($paths) => $paths->push(route($route, [], false)))
        ->unique()
        ->values()
        ->all();
@endphp

<div x-data="{ expanded: {{ $sectionActive ? 'true' : 'false' }} }" @sidebar-menu-open.window="if ($event.detail !== '{{ $section }}') expanded = false" @sidebar-route-changed.window="if ($event.detail === '{{ $section }}') expanded = true; else if ($event.detail) expanded = false" data-sidebar-section="{{ $section }}" data-sidebar-active-paths="{{ json_encode($sectionPaths) }}" class="space-y-1">
    <div data-sidebar-section-trigger @class(['flex items-center rounded-md text-sm font-medium transition-colors', 'bg-surface-muted font-semibold text-foreground' => $sectionActive, 'text-muted hover:bg-surface-muted hover:text-foreground' => ! $sectionActive])>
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
                $childRoute = is_array($child) && isset($child['route']) ? route($child['route'], $child['params'] ?? [], false) : '#';
                $childActivePaths = is_array($child) && isset($child['route'])
                    ? array_values(array_unique(array_map(
                        fn (string $activeRoute): string => route($activeRoute, $activeRoute === $child['route'] ? ($child['params'] ?? []) : [], false),
                        $child['active_routes'] ?? [$child['route']],
                    )))
                    : [];
                $childActive = is_array($child) && isset($child['route'])
                    ? $childIsActive($child)
                    : request()->routeIs($route ?? '') && request()->query('view', 'mapping-workspace') === str()->slug($childLabel);
            @endphp
            <a href="{{ $childRoute }}" wire:navigate data-sidebar-link data-sidebar-active-paths="{{ json_encode($childActivePaths) }}" aria-current="{{ $childActive ? 'page' : 'false' }}" @class(['sidebar-submenu-link block rounded px-3 py-1.5 text-xs transition-colors', 'sidebar-submenu-link-active bg-surface-muted font-semibold text-foreground' => $childActive, 'text-muted hover:bg-surface-muted hover:text-foreground' => ! $childActive])>{{ $childLabel }}</a>
        @endforeach
    </div>
</div>
