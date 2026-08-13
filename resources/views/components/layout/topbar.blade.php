@php
    $module = match (true) {
        request()->routeIs('sources.*') || request()->route('section') === 'cross-walks' => 'Data Ingestion',
        request()->routeIs('sha.accounts') || request()->route('section') === 'statistical-accounts' => 'Health Accounts Engine',
        request()->route('section') === 'simulator' => 'Simulator',
        default => 'Analytics & Publication',
    };
@endphp

<header class="flex h-16 items-center justify-between border-b border-border bg-surface px-4 sm:px-8" aria-label="Application header">
    <div class="flex items-center gap-3">
        <button type="button" class="rounded-md p-2 text-muted hover:bg-surface-muted lg:hidden" @click="sidebarOpen = true" aria-label="Open navigation"><x-ui.icon name="menu" size="5" /></button>
        <div class="hidden items-center gap-2 text-sm sm:flex"><span class="text-muted">Ethiopia /</span><span class="font-semibold text-primary">{{ $module }}</span></div>
    </div>
    <div class="flex items-center gap-2 sm:gap-4">
        <x-ui.icon-button label="Search"><x-ui.icon name="search" size="4.5" /></x-ui.icon-button>
        <x-ui.icon-button label="Notifications"><x-ui.icon name="notifications" size="4.5" /></x-ui.icon-button>
        <div class="hidden h-6 w-px bg-border sm:block"></div>
        <x-dropdown align="right" width="48">
            <x-slot name="trigger">
                <button type="button" class="flex items-center gap-2 rounded-md px-2 py-1.5 text-left hover:bg-surface-muted" aria-label="Open account menu">
                    <span class="flex size-8 items-center justify-center rounded-full bg-primary-soft text-xs font-bold text-primary-strong">{{ strtoupper(substr(Auth::user()->name, 0, 1)) }}</span>
                    <span class="hidden text-sm sm:block"><span class="block font-semibold text-foreground">{{ Auth::user()->name }}</span><span class="block text-xs text-muted">Data analyst</span></span>
                    <x-ui.icon name="chevron-down" size="4" class="text-muted" />
                </button>
            </x-slot>
            <x-slot name="content">
                <div class="px-4 py-3"><p class="text-sm font-semibold text-foreground">{{ Auth::user()->name }}</p><p class="text-xs text-muted">{{ Auth::user()->email }}</p></div>
                <div class="border-t border-border"></div>
                <x-dropdown-link href="{{ route('profile.show') }}">Profile settings</x-dropdown-link>
                <form method="POST" action="{{ route('logout') }}" x-data>@csrf<x-dropdown-link href="{{ route('logout') }}" @click.prevent="$root.submit();">Sign out</x-dropdown-link></form>
            </x-slot>
        </x-dropdown>
    </div>
</header>
