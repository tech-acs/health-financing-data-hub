@props(['label', 'section', 'icon' => null, 'children' => [], 'route' => null])

@php
    $childIsActive = function (array|string $child): bool {
        if (! is_array($child) || ! isset($child['route']) || ! request()->routeIs(...($child['active_routes'] ?? [$child['route']])) ) {
            return false;
        }
        $parameter = array_key_first($child['params'] ?? []);

        return $parameter === null
            || request()->route($parameter) === $child['params'][$parameter]
            || request()->route($parameter) === null;
    };
    $childRouteActive = collect($children)->contains($childIsActive);
    $sectionActive = ($route !== null && request()->routeIs($route)) || $childRouteActive;
@endphp

<div x-data="{ expanded: {{ $sectionActive ? 'true' : 'false' }} }" @sidebar-menu-open.window="if ($event.detail !== '{{ $section }}') expanded = false" class="space-y-1">
    <div @class(['flex items-center rounded-md text-sm font-medium transition-colors', 'bg-primary-soft text-primary-strong' => $sectionActive, 'text-muted hover:bg-surface-muted hover:text-foreground' => ! $sectionActive])>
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
    <div id="sidebar-{{ $section }}-children" x-cloak x-show="expanded" x-transition.opacity class="ml-7 space-y-0.5 border-l border-border pl-3">
        @foreach ($children as $child)
            @php
                $childLabel = is_array($child) ? $child['label'] : $child;
                $childRoute = is_array($child) && isset($child['route']) ? route($child['route'], $child['params'] ?? []) : '#';
                $childParameter = is_array($child) ? array_key_first($child['params'] ?? []) : null;
                $childActive = is_array($child) && isset($child['route'])
                    ? $childIsActive($child)
                    : request()->routeIs($route ?? '') && request()->query('view', 'mapping-workspace') === str()->slug($childLabel);
            @endphp
            <a href="{{ $childRoute }}" wire:navigate aria-current="{{ $childActive ? 'page' : 'false' }}" @class(['block rounded px-3 py-1.5 text-xs transition-colors', 'bg-primary-soft font-semibold text-primary-strong' => $childActive, 'text-muted hover:bg-surface-muted hover:text-foreground' => ! $childActive])>{{ $childLabel }}</a>
        @endforeach
    </div>
</div>
