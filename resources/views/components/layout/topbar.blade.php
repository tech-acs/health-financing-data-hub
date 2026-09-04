@php
    $openAccountingRounds = \App\Models\AccountingRound::query()
        ->where('country_code', config('health_financing.instance.country_code'))
        ->where('status', 'OPEN')
        ->with('periods')
        ->orderBy('name')
        ->get();
    $module = match (true) {
        request()->routeIs('dashboard') => 'Overview',
        request()->routeIs('help.*') => 'Guidance & Reference',
        request()->routeIs('workspace.sources.crosswalks*') || request()->route('section') === 'cross-walks' => 'Health Accounts Engine',
        request()->routeIs('workspace.sources.*') => 'Data Ingestion',
        request()->routeIs('administration.*') => 'System',
        request()->routeIs('workspace.sha.accounts*') || request()->route('section') === 'statistical-accounts' => 'Health Accounts Engine',
        request()->routeIs('workspace.simulator*') || request()->route('section') === 'simulator' => 'Simulator',
        default => 'Analytics & Publication',
    };
@endphp

<header class="flex h-16 items-center justify-between border-b border-border bg-surface px-4 sm:px-8" aria-label="Application header">
    <div class="flex items-center gap-3">
        <button type="button" class="rounded-md p-2 text-muted hover:bg-surface-muted lg:hidden" @click="sidebarOpen = true" aria-label="Open navigation"><x-ui.icon name="menu" size="5" /></button>
        <div class="hidden items-center gap-2 text-sm sm:flex"><span class="text-muted">Data Hub /</span><span class="font-semibold text-primary">{{ $module }}</span></div>
    </div>
    <div class="flex items-center gap-1 sm:gap-2">
        <div class="relative" x-data="{ open: false }" @click.away="open = false" @keydown.escape.window="open = false">
            <x-ui.icon-button class="size-10" label="Notifications" @click="open = ! open" x-bind:aria-expanded="open.toString()" aria-controls="topbar-notifications-menu">
                <x-ui.icon name="notifications" size="5" />
            </x-ui.icon-button>
            <div id="topbar-notifications-menu" x-cloak x-show="open" x-transition.opacity class="absolute right-0 z-50 mt-2 w-72 rounded-md border border-border bg-surface p-4 shadow-[0_12px_32px_rgba(27,43,39,0.1)]" role="status" aria-live="polite">
                <p class="text-sm font-semibold text-foreground">Notifications</p>
                <p class="mt-1 text-xs leading-5 text-muted">No new notifications. Workflow updates will appear here.</p>
            </div>
        </div>

        <div class="relative" x-data="guideMenu" @click.away="open = false" @keydown.escape.window="open = false" @guide-progress.window="updateProgress">
            <x-ui.icon-button class="size-10" label="Guidance and reference" @click="open = ! open" x-bind:aria-expanded="open.toString()" aria-controls="topbar-help-menu">
                <x-ui.icon name="help" size="5" />
            </x-ui.icon-button>
            <div id="topbar-help-menu" x-cloak x-show="open" x-transition.opacity class="absolute right-0 z-50 mt-2 w-64 rounded-md border border-border bg-surface p-2 shadow-[0_12px_32px_rgba(27,43,39,0.1)]" role="menu">
                <p class="px-3 py-2 text-xs font-bold uppercase tracking-[0.14em] text-muted">Guidance &amp; Reference</p>
                <button type="button" class="flex w-full items-center justify-between rounded-md px-3 py-2 text-left text-sm text-foreground hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" role="menuitem" @click="open = false; window.dispatchEvent(new CustomEvent('guide-open'))"><span>Guide</span><span x-show="started" class="text-[10px] font-semibold uppercase tracking-wider text-primary" x-text="`Step ${step} of ${total}`"></span></button>
                <a href="{{ route('help.how-the-data-hub-works') }}" wire:navigate class="flex w-full items-center rounded-md px-3 py-2 text-sm text-foreground hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" role="menuitem" @click="open = false" @if(request()->routeIs('help.how-the-data-hub-works')) aria-current="page" @endif>How the Data Hub Works</a>
                <a href="{{ route('help.sha-2011-primer') }}" wire:navigate class="flex w-full items-center rounded-md px-3 py-2 text-sm text-foreground hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" role="menuitem" @click="open = false" @if(request()->routeIs('help.sha-2011-primer')) aria-current="page" @endif>SHA 2011 Primer</a>
                <a href="{{ route('help.icha-codes') }}" wire:navigate class="flex w-full items-center rounded-md px-3 py-2 text-sm text-foreground hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" role="menuitem" @click="open = false" @if(request()->routeIs('help.icha-codes')) aria-current="page" @endif>ICHA Codes</a>
                <div class="mt-1 border-t border-border pt-1">
                    <button type="button" disabled class="flex w-full cursor-not-allowed items-center justify-between rounded-md px-3 py-2 text-left text-sm text-muted/60" role="menuitem"><span>Documentation</span><span class="text-[10px] uppercase tracking-wider">Soon</span></button>
                </div>
            </div>
        </div>

        <a href="{{ url('/') }}" class="inline-flex size-10 items-center justify-center rounded-md border border-transparent text-muted transition-colors hover:bg-surface-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" aria-label="Go to public site" title="Go to public site">
            <x-ui.icon name="external-link" size="5" />
        </a>

        <div class="relative" x-data="{ open: false, selected: 'English' }" @click.away="open = false" @keydown.escape.window="open = false">
            <button type="button" class="inline-flex min-h-10 items-center gap-1.5 rounded-md border border-transparent px-2.5 text-sm font-semibold text-muted transition-colors hover:bg-surface-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" @click="open = ! open" x-bind:aria-expanded="open.toString()" aria-controls="topbar-language-menu" aria-label="Change language">
                <span class="flex h-5 items-center leading-none" x-text="selected === 'English' ? 'EN' : 'FR'"></span>
            </button>
            <div id="topbar-language-menu" x-cloak x-show="open" x-transition.opacity class="absolute right-0 z-50 mt-2 w-44 rounded-md border border-border bg-surface p-2 shadow-[0_12px_32px_rgba(27,43,39,0.1)]" role="menu">
                <p class="px-3 py-2 text-xs font-bold uppercase tracking-[0.14em] text-muted">Language</p>
                <button type="button" class="flex w-full items-center justify-between rounded-md px-3 py-2 text-left text-sm text-foreground hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" @click="selected = 'English'; open = false" role="menuitem"><span>English</span><span x-show="selected === 'English'" class="text-xs font-semibold text-primary">Active</span></button>
                <button type="button" class="flex w-full items-center justify-between rounded-md px-3 py-2 text-left text-sm text-foreground hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" @click="selected = 'French'; open = false" role="menuitem"><span>French</span><span x-show="selected === 'French'" class="text-xs font-semibold text-primary">Active</span></button>
                <p class="px-3 pt-2 text-[11px] leading-4 text-muted">Translation support will be added in a future update.</p>
            </div>
        </div>

        @if ($openAccountingRounds->isNotEmpty())
            <x-ui.select class="hidden max-w-52 sm:block" text-size="xs" aria-label="Accounting round" onchange="window.location = this.value">
                    <option value="{{ request()->fullUrlWithQuery(['round' => '']) }}">Accounting round</option>
                    @foreach ($openAccountingRounds as $accountingRound)
                        <option value="{{ request()->fullUrlWithQuery(['round' => $accountingRound->id]) }}" @selected((string) request()->query('round') === (string) $accountingRound->id)>{{ $accountingRound->name }}</option>
                    @endforeach
            </x-ui.select>
        @endif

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
