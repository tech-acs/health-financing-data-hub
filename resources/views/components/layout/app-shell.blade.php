<div x-data="{ sidebarOpen: false }" class="flex min-h-screen bg-background">
    <div x-cloak x-show="sidebarOpen" class="fixed inset-0 z-40 bg-foreground/40 lg:hidden" @click="sidebarOpen = false" aria-hidden="true"></div>
    <div class="fixed inset-y-0 left-0 z-50 -translate-x-full transition-transform lg:sticky lg:top-0 lg:h-screen lg:translate-x-0" :class="{ 'translate-x-0': sidebarOpen }">
        @persist('sidebar')
            <x-layout.sidebar />
        @endpersist
    </div>
    <div class="flex min-w-0 flex-1 flex-col">
        <x-layout.topbar />
        <main class="flex-1 px-4 py-7 sm:px-8 sm:py-9">
            <div class="mx-auto max-w-[1440px]">{{ $slot }}</div>
        </main>
        <x-layout.guide />
    </div>
</div>
