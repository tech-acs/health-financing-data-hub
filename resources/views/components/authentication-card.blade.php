@props(['wide' => false])

<div @class([
    'min-h-screen lg:grid',
    'lg:grid-cols-[minmax(0,1fr)_minmax(28rem,34rem)]' => ! $wide,
    'lg:grid-cols-[minmax(20rem,0.7fr)_minmax(0,1.3fr)]' => $wide,
])>
    <aside class="hidden border-r border-border bg-surface-muted lg:flex lg:flex-col lg:justify-between lg:p-12 xl:p-16">
        <div>
            <div class="flex items-center gap-3">
                <x-application-mark class="size-10" />
                <div class="text-sm font-semibold leading-tight tracking-tight text-foreground">
                    Health Financing<br><span class="font-normal text-muted">Data Hub</span>
                </div>
            </div>

            <div class="mt-24 max-w-xl">
                <p class="text-xs font-bold uppercase tracking-[0.18em] text-primary">Health financing workspace</p>
                <h1 class="mt-5 text-4xl font-semibold tracking-tight text-foreground xl:text-5xl">Evidence you can trace. Accounts you can trust.</h1>
                <p class="mt-6 max-w-lg text-base leading-7 text-muted">A governed workspace for assembling health-financing evidence, producing SHA 2011 accounts, and publishing accountable analysis.</p>
            </div>
        </div>

        <div class="grid max-w-xl grid-cols-3 gap-6 border-t border-border pt-6 text-xs text-muted">
            <div><p class="font-semibold text-foreground">Source data</p><p class="mt-1">Provenance first</p></div>
            <div><p class="font-semibold text-foreground">SHA 2011</p><p class="mt-1">Canonical accounts</p></div>
            <div><p class="font-semibold text-foreground">Publication</p><p class="mt-1">Governed outputs</p></div>
        </div>
    </aside>

    <main class="flex min-h-screen flex-col px-5 py-8 sm:px-8 sm:py-10 lg:px-12 xl:px-16">
            <div @class(['mx-auto flex w-full flex-1 flex-col justify-center', 'max-w-5xl' => $wide, 'max-w-md' => ! $wide])>
            <div class="mb-8 lg:hidden">
                {{ $logo }}
            </div>

            <div class="mb-8 hidden lg:block">
                <p class="text-xs font-bold uppercase tracking-[0.18em] text-primary">Health Financing Data Hub</p>
                <p class="mt-2 text-sm text-muted">Sign in to the health financing data governance workspace.</p>
            </div>

            <div class="rounded-panel border border-border bg-surface p-6 shadow-[0_12px_32px_rgba(27,43,39,0.06)] sm:p-8">
                {{ $slot }}
            </div>

            <p class="mt-6 text-center text-xs leading-5 text-muted">Protected workspace · Health financing data</p>
        </div>
    </main>
</div>
