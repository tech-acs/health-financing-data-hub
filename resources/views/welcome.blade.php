<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="description" content="Connect existing financial and health systems to produce timely, comparable, traceable SHA 2011 evidence.">
        <title>Health Financing Data Hub</title>
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700&display=swap" rel="stylesheet" />
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="bg-background font-sans text-foreground antialiased">
        <div class="min-h-screen overflow-hidden">
            <header class="border-b border-border bg-surface/95">
                <div class="mx-auto flex max-w-7xl items-center justify-between gap-6 px-5 py-4 sm:px-8 lg:px-10">
                    <a href="{{ url('/') }}" class="rounded-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" aria-label="Health Financing Data Hub home">
                        <x-application-logo />
                    </a>
                    <div class="hidden items-center gap-5 lg:flex">
                        <a href="#capabilities" class="rounded-md text-sm text-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Capabilities</a>
                        <x-layout.public-navigation />
                    </div>
                    <div class="flex items-center gap-3">
                        @auth
                            <x-ui.button href="{{ route('dashboard') }}" size="sm">Open workspace <x-ui.icon name="arrow-right" size="4" /></x-ui.button>
                        @else
                            <a href="{{ route('login') }}" class="inline-flex min-h-10 items-center justify-center rounded-md px-3 text-sm font-semibold text-primary-strong underline-offset-4 hover:bg-primary-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Sign in</a>
                        @endauth
                    </div>
                </div>
                @php($publicModules = app(\App\Services\PresentationModuleService::class)->navigation(auth()->user()))
                <nav class="flex gap-2 overflow-x-auto border-t border-border px-5 py-3 text-sm text-muted lg:hidden" aria-label="Landing page module navigation">
                    @foreach ($publicModules as $module)
                        <a href="{{ route($module['route']) }}" class="shrink-0 rounded-md px-2 py-1 hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">{{ $module['label'] }}</a>
                    @endforeach
                </nav>
            </header>

            <main>
                <section class="relative border-b border-border bg-surface">
                    <div class="mx-auto grid max-w-7xl gap-12 px-5 py-16 sm:px-8 sm:py-20 lg:grid-cols-[minmax(0,1fr)_minmax(420px,0.86fr)] lg:items-center lg:gap-16 lg:px-10 lg:py-28">
                        <div class="max-w-2xl">
                            <p class="text-xs font-bold uppercase tracking-[0.18em] text-primary">A governed data workspace</p>
                            <h1 class="mt-5 max-w-2xl text-4xl font-semibold leading-[1.08] tracking-[-0.04em] text-foreground sm:text-6xl">Turn health financing data into evidence you can trust.</h1>
                            <p class="mt-6 max-w-xl text-base leading-7 text-muted sm:text-lg">Connect existing financial and health systems to produce timely, granular, comparable SHA 2011 evidence without rebuilding the evidence base through ad hoc studies every few years.</p>
                            <div class="mt-8 flex flex-wrap items-center gap-3">
                                @auth
                                    <x-ui.button href="{{ route('dashboard') }}">Open the workspace <x-ui.icon name="arrow-right" size="4" /></x-ui.button>
                                @else
                                    <x-ui.button href="{{ route('login') }}">Sign in to the Data Hub <x-ui.icon name="arrow-right" size="4" /></x-ui.button>
                                @endauth
                                <a href="#workflow" class="inline-flex min-h-10 items-center gap-2 rounded-md border border-border bg-surface px-4 py-2 text-sm font-semibold text-foreground hover:border-primary hover:text-primary-strong focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">See how it works <x-ui.icon name="chevron-down" size="4" /></a>
                            </div>
                            <div class="mt-10 flex flex-wrap gap-x-6 gap-y-3 border-t border-border pt-5 text-xs text-muted">
                                <span class="inline-flex items-center gap-2"><span class="size-2 rounded-full bg-success"></span>Timely, comparable evidence</span>
                                <span class="inline-flex items-center gap-2"><span class="size-2 rounded-full bg-primary"></span>Disaggregation for allocation</span>
                                <span class="inline-flex items-center gap-2"><span class="size-2 rounded-full bg-info"></span>Figures traceable to transactions</span>
                            </div>
                        </div>

                        <div class="relative" aria-label="Illustration of the governed data workflow">
                            <div class="absolute -inset-8 -z-10 opacity-50" aria-hidden="true" style="background-image: linear-gradient(to right, rgb(var(--color-border) / .45) 1px, transparent 1px), linear-gradient(to bottom, rgb(var(--color-border) / .45) 1px, transparent 1px); background-size: 28px 28px;"></div>
                            <div class="rounded-panel border border-border bg-surface p-4 shadow-soft sm:p-5">
                                <div class="flex items-center justify-between border-b border-border pb-4">
                                    <div>
                                        <p class="text-xs font-bold uppercase tracking-[0.14em] text-primary">Evidence pipeline</p>
                                        <p class="mt-1 text-sm font-semibold text-foreground">From source to publication</p>
                                    </div>
                                    <x-ui.badge variant="success">Governed</x-ui.badge>
                                </div>
                                <div class="mt-5 space-y-3">
                                    <div class="flex items-center gap-3 rounded-md border border-border bg-surface-muted p-3">
                                        <span class="flex size-9 shrink-0 items-center justify-center rounded-md bg-primary-soft text-primary-strong"><x-ui.icon name="sources" size="5" /></span>
                                        <div class="min-w-0 flex-1"><p class="text-sm font-semibold text-foreground">Authorized source data</p><p class="mt-0.5 truncate text-xs text-muted">Identity, scope, period, and payload retained</p></div>
                                        <x-ui.badge variant="info">Staged</x-ui.badge>
                                    </div>
                                    <div class="ml-5 h-3 border-l border-dashed border-primary/50" aria-hidden="true"></div>
                                    <div class="flex items-center gap-3 rounded-md border border-border bg-surface-muted p-3">
                                        <span class="flex size-9 shrink-0 items-center justify-center rounded-md bg-primary-soft text-primary-strong"><x-ui.icon name="crosswalks" size="5" /></span>
                                        <div class="min-w-0 flex-1"><p class="text-sm font-semibold text-foreground">ICHA cross-walks</p><p class="mt-0.5 truncate text-xs text-muted">Rules and mapping lineage reviewed together</p></div>
                                        <x-ui.badge variant="success">Mapped</x-ui.badge>
                                    </div>
                                    <div class="ml-5 h-3 border-l border-dashed border-primary/50" aria-hidden="true"></div>
                                    <div class="flex items-center gap-3 rounded-md border border-primary/30 bg-primary-soft/40 p-3">
                                        <span class="flex size-9 shrink-0 items-center justify-center rounded-md bg-surface text-primary-strong"><x-ui.icon name="accounts" size="5" /></span>
                                        <div class="min-w-0 flex-1"><p class="text-sm font-semibold text-foreground">SHA 2011 account</p><p class="mt-0.5 truncate text-xs text-muted">Reconciled cells with source-of-record evidence</p></div>
                                        <x-ui.badge variant="success">Verified</x-ui.badge>
                                    </div>
                                    <div class="ml-5 h-3 border-l border-dashed border-primary/50" aria-hidden="true"></div>
                                    <div class="flex items-center gap-3 rounded-md border border-border bg-surface-muted p-3">
                                        <span class="flex size-9 shrink-0 items-center justify-center rounded-md bg-primary-soft text-primary-strong"><x-ui.icon name="releases" size="5" /></span>
                                        <div class="min-w-0 flex-1"><p class="text-sm font-semibold text-foreground">Publication package</p><p class="mt-0.5 truncate text-xs text-muted">Versioned outputs ready for governed release</p></div>
                                        <x-ui.badge variant="warning">Review</x-ui.badge>
                                    </div>
                                </div>
                                <div class="mt-5 flex items-center justify-between border-t border-border pt-4 text-xs text-muted"><span>Lineage preserved at every step</span><span class="font-mono text-[11px] text-primary-strong">release-v1</span></div>
                            </div>
                        </div>
                    </div>
                </section>

                <section id="capabilities" class="mx-auto max-w-7xl scroll-mt-8 px-5 py-16 sm:px-8 lg:px-10 lg:py-24">
                    <div class="max-w-2xl"><p class="text-xs font-bold uppercase tracking-[0.18em] text-primary">One connected platform</p><h2 class="mt-4 text-3xl font-semibold tracking-tight text-foreground sm:text-4xl">Built for the full evidence lifecycle.</h2><p class="mt-4 text-base leading-7 text-muted">Together, financial and health data provide the disaggregation needed to direct resources by scheme, provider, function, geography, and period.</p></div>
                    <div class="mt-10 grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                        <article class="group rounded-panel border border-border bg-surface p-5 transition-colors hover:border-primary/50 hover:bg-surface-muted">
                            <div class="flex size-11 items-center justify-center rounded-md bg-primary-soft text-primary-strong"><x-ui.icon name="sources" size="6" /></div><p class="mt-6 text-xs font-bold uppercase tracking-[0.14em] text-primary">01 / Data Ingestion</p><h3 class="mt-2 text-lg font-semibold text-foreground">Start with source truth.</h3><p class="mt-3 text-sm leading-6 text-muted">Authorize, receive, stage, and review source data without losing its original identity or scope.</p><a href="#workflow" class="mt-5 inline-flex items-center gap-2 text-sm font-semibold text-primary-strong underline-offset-4 group-hover:underline">Explore the workflow <x-ui.icon name="arrow-right" size="4" /></a>
                        </article>
                        <article class="group rounded-panel border border-border bg-surface p-5 transition-colors hover:border-primary/50 hover:bg-surface-muted">
                            <div class="flex size-11 items-center justify-center rounded-md bg-primary-soft text-primary-strong"><x-ui.icon name="accounts" size="6" /></div><p class="mt-6 text-xs font-bold uppercase tracking-[0.14em] text-primary">02 / Health Accounts Engine</p><h3 class="mt-2 text-lg font-semibold text-foreground">Make accounts comparable.</h3><p class="mt-3 text-sm leading-6 text-muted">Organize SHA 2011 cells, reconciliation checks, and balancing adjustments around explicit evidence.</p><a href="#governance" class="mt-5 inline-flex items-center gap-2 text-sm font-semibold text-primary-strong underline-offset-4 group-hover:underline">See the controls <x-ui.icon name="arrow-right" size="4" /></a>
                        </article>
                        <article class="group rounded-panel border border-border bg-surface p-5 transition-colors hover:border-primary/50 hover:bg-surface-muted">
                            <div class="flex size-11 items-center justify-center rounded-md bg-primary-soft text-primary-strong"><x-ui.icon name="indicators" size="6" /></div><p class="mt-6 text-xs font-bold uppercase tracking-[0.14em] text-primary">03 / Analytics &amp; Publication</p><h3 class="mt-2 text-lg font-semibold text-foreground">Publish with context.</h3><p class="mt-3 text-sm leading-6 text-muted">Define indicators, pin dependencies, assess quality, and assemble release packages that retain lineage.</p><a href="#workflow" class="mt-5 inline-flex items-center gap-2 text-sm font-semibold text-primary-strong underline-offset-4 group-hover:underline">Follow the evidence <x-ui.icon name="arrow-right" size="4" /></a>
                        </article>
                        <article class="group rounded-panel border border-border bg-surface p-5 transition-colors hover:border-primary/50 hover:bg-surface-muted">
                            <div class="flex size-11 items-center justify-center rounded-md bg-primary-soft text-primary-strong"><x-ui.icon name="simulator" size="6" /></div><p class="mt-6 text-xs font-bold uppercase tracking-[0.14em] text-primary">04 / Simulator</p><h3 class="mt-2 text-lg font-semibold text-foreground">Explore scenarios safely.</h3><p class="mt-3 text-sm leading-6 text-muted">Run scenario work against pinned baselines while keeping modeled results separate from observed evidence.</p><a href="#governance" class="mt-5 inline-flex items-center gap-2 text-sm font-semibold text-primary-strong underline-offset-4 group-hover:underline">Understand the boundary <x-ui.icon name="arrow-right" size="4" /></a>
                        </article>
                    </div>
                </section>

                <section id="workflow" class="scroll-mt-8 border-y border-border bg-surface-muted">
                    <div class="mx-auto grid max-w-7xl gap-12 px-5 py-16 sm:px-8 lg:grid-cols-[0.8fr_1.2fr] lg:items-center lg:px-10 lg:py-24">
                        <div><p class="text-xs font-bold uppercase tracking-[0.18em] text-primary">A clear chain of custody</p><h2 class="mt-4 text-3xl font-semibold tracking-tight text-foreground sm:text-4xl">Every result has a story.</h2><p class="mt-4 max-w-md text-base leading-7 text-muted">The hub connects decisions that are often scattered across files, spreadsheets, and publication cycles into a workflow that can be reviewed step by step.</p></div>
                        <ol class="grid gap-3 sm:grid-cols-2" aria-label="Data Hub workflow steps">
                            <li class="relative rounded-panel border border-border bg-surface p-5"><span class="font-mono text-xs text-primary-strong">01</span><h3 class="mt-4 text-base font-semibold text-foreground">Authorize</h3><p class="mt-2 text-sm leading-6 text-muted">Define who can provide which data and for what purpose.</p></li>
                            <li class="relative rounded-panel border border-border bg-surface p-5"><span class="font-mono text-xs text-primary-strong">02</span><h3 class="mt-4 text-base font-semibold text-foreground">Ingest and map</h3><p class="mt-2 text-sm leading-6 text-muted">Preserve payloads while applying reviewed cross-walk rules.</p></li>
                            <li class="relative rounded-panel border border-border bg-surface p-5"><span class="font-mono text-xs text-primary-strong">03</span><h3 class="mt-4 text-base font-semibold text-foreground">Reconcile</h3><p class="mt-2 text-sm leading-6 text-muted">Resolve source-of-record decisions and account checks.</p></li>
                            <li class="relative rounded-panel border border-border bg-surface p-5"><span class="font-mono text-xs text-primary-strong">04</span><h3 class="mt-4 text-base font-semibold text-foreground">Release</h3><p class="mt-2 text-sm leading-6 text-muted">Package evidence with quality, limitations, and provenance.</p></li>
                        </ol>
                    </div>
                </section>

                <section id="governance" class="mx-auto max-w-7xl scroll-mt-8 px-5 py-16 sm:px-8 lg:px-10 lg:py-24">
                    <div class="grid gap-12 lg:grid-cols-[1fr_1.15fr] lg:items-start">
                        <div><p class="text-xs font-bold uppercase tracking-[0.18em] text-primary">Designed for confidence</p><h2 class="mt-4 text-3xl font-semibold tracking-tight text-foreground sm:text-4xl">Governance is part of the data model.</h2><p class="mt-4 max-w-lg text-base leading-7 text-muted">Reported figures remain linked to systems of record, creating an auditable path from source transactions through mapping, review, and release.</p>@auth<x-ui.button class="mt-7" href="{{ route('dashboard') }}">Open the workspace <x-ui.icon name="arrow-right" size="4" /></x-ui.button>@else<x-ui.button class="mt-7" href="{{ route('login') }}">Sign in to continue <x-ui.icon name="arrow-right" size="4" /></x-ui.button>@endauth</div>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div class="rounded-panel border border-border bg-surface p-5"><x-ui.icon name="governance" size="6" class="text-primary-strong" /><h3 class="mt-5 text-base font-semibold text-foreground">Explicit approvals</h3><p class="mt-2 text-sm leading-6 text-muted">Review gates keep decisions visible and prevent silent promotion of uncertain records.</p></div>
                            <div class="rounded-panel border border-border bg-surface p-5"><x-ui.icon name="review" size="6" class="text-primary-strong" /><h3 class="mt-5 text-base font-semibold text-foreground">Immutable history</h3><p class="mt-2 text-sm leading-6 text-muted">Changes, rejections, withdrawals, and supersessions remain available for audit.</p></div>
                            <div class="rounded-panel border border-border bg-surface p-5"><x-ui.icon name="crosswalks" size="6" class="text-primary-strong" /><h3 class="mt-5 text-base font-semibold text-foreground">Pinned lineage</h3><p class="mt-2 text-sm leading-6 text-muted">Outputs retain the source, rule, version, period, and dependency context behind them.</p></div>
                            <div class="rounded-panel border border-border bg-surface p-5"><x-ui.icon name="simulator" size="6" class="text-primary-strong" /><h3 class="mt-5 text-base font-semibold text-foreground">Safe exploration</h3><p class="mt-2 text-sm leading-6 text-muted">Modeled scenarios stay distinct from observed facts and approved publication evidence.</p></div>
                        </div>
                    </div>
                </section>

                <section class="border-t border-border bg-primary-soft/50">
                    <div class="mx-auto flex max-w-7xl flex-col gap-6 px-5 py-12 sm:px-8 lg:flex-row lg:items-center lg:justify-between lg:px-10">
                        <div><p class="text-xs font-bold uppercase tracking-[0.18em] text-primary-strong">Ready when you are</p><h2 class="mt-3 text-2xl font-semibold tracking-tight text-foreground">Work from evidence, not fragments.</h2><p class="mt-2 max-w-xl text-sm leading-6 text-muted">Sign in to continue your work across the Data Hub modules.</p></div>
                        @auth
                            <x-ui.button href="{{ route('dashboard') }}">Open the workspace <x-ui.icon name="arrow-right" size="4" /></x-ui.button>
                        @else
                            <x-ui.button href="{{ route('login') }}">Sign in to the Data Hub <x-ui.icon name="arrow-right" size="4" /></x-ui.button>
                        @endauth
                    </div>
                </section>
            </main>

            <footer class="border-t border-border bg-surface">
                <div class="mx-auto flex max-w-7xl flex-col gap-4 px-5 py-6 text-xs text-muted sm:flex-row sm:items-center sm:justify-between sm:px-8 lg:px-10">
                    <div class="flex items-center gap-3"><x-application-mark class="size-7" /><span>Health Financing Data Hub</span></div>
                    <p>Evidence infrastructure for clear, accountable decisions.</p>
                </div>
            </footer>
        </div>
    </body>
</html>
