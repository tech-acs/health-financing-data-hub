<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Guidance & Reference'], ['label' => 'SHA 2011 Primer']]" />
    <x-layout.page-header eyebrow="Framework reference" title="SHA 2011 Primer" description="A brief introduction to the international framework this application uses to organise health expenditure." />

    <div class="mt-8 grid gap-6 lg:grid-cols-[minmax(0,1.5fr)_minmax(18rem,0.7fr)]">
        <section aria-labelledby="what-is-sha">
            <p class="text-xs font-bold uppercase tracking-[0.14em] text-primary">The standard</p>
            <h2 id="what-is-sha" class="mt-2 text-2xl font-semibold tracking-tight text-foreground">A common language for health spending</h2>
            <div class="mt-4 space-y-4 text-sm leading-7 text-muted">
                <p><strong class="font-semibold text-foreground">A System of Health Accounts 2011</strong> is the international statistical standard developed by the OECD, Eurostat, and the World Health Organization for describing financial flows related to health care.</p>
                <p>It defines what counts as health expenditure, how expenditure is classified, and how countries can produce comparable accounts. It focuses on the final consumption of health care goods and services, while recording capital expenditure separately.</p>
                <p>SHA is the accounting framework. <strong class="font-semibold text-foreground">ICHA</strong>, the International Classification for Health Accounts, is the coding vocabulary used inside that framework.</p>
            </div>
        </section>

        <x-ui.panel title="In one sentence" description="SHA 2011 answers three questions about every health expenditure.">
            <dl class="space-y-4 text-sm">
                <div><dt class="font-semibold text-foreground">What?</dt><dd class="mt-1 text-muted">The health care function consumed.</dd></div>
                <div><dt class="font-semibold text-foreground">Who delivered it?</dt><dd class="mt-1 text-muted">The health care provider.</dd></div>
                <div><dt class="font-semibold text-foreground">How was it financed?</dt><dd class="mt-1 text-muted">The financing scheme.</dd></div>
            </dl>
        </x-ui.panel>
    </div>

    <x-health-accounts.tri-axial-diagram class="mt-8" />

    <section class="mt-8" aria-labelledby="cross-tables">
        <div class="max-w-3xl">
            <p class="text-xs font-bold uppercase tracking-[0.14em] text-primary">From classifications to accounts</p>
            <h2 id="cross-tables" class="mt-2 text-xl font-semibold text-foreground">The three core cross-tables</h2>
            <p class="mt-2 text-sm leading-6 text-muted">Pairing the axes reveals different policy questions while preserving the same expenditure total.</p>
        </div>
        <div class="mt-5 grid gap-4 md:grid-cols-3">
            <x-ui.card>
                <p class="font-mono text-sm font-semibold text-primary">HC x HF</p>
                <h3 class="mt-3 font-semibold text-foreground">Functions by schemes</h3>
                <p class="mt-2 text-sm leading-6 text-muted">Shows which financing arrangements pay for each type of care.</p>
            </x-ui.card>
            <x-ui.card>
                <p class="font-mono text-sm font-semibold text-primary">HC x HP</p>
                <h3 class="mt-3 font-semibold text-foreground">Functions by providers</h3>
                <p class="mt-2 text-sm leading-6 text-muted">Shows where different types of care are delivered.</p>
            </x-ui.card>
            <x-ui.card>
                <p class="font-mono text-sm font-semibold text-primary">HP x HF</p>
                <h3 class="mt-3 font-semibold text-foreground">Providers by schemes</h3>
                <p class="mt-2 text-sm leading-6 text-muted">Shows which financing arrangements purchase care from each provider type.</p>
            </x-ui.card>
        </div>
    </section>

    <x-ui.panel class="mt-8" title="The balancing principle" description="The triangle is also a consistency check, not only a classification diagram.">
        <div class="grid gap-5 lg:grid-cols-[minmax(0,0.8fr)_minmax(0,1.2fr)] lg:items-center">
            <p class="font-mono text-center text-lg font-semibold text-primary-strong sm:text-xl">Total HC = Total HP = Total HF</p>
            <p class="text-sm leading-6 text-muted">The three axes answer different questions, so their breakdowns are not expected to look the same. They should nevertheless describe the same current health expenditure total. If the totals do not reconcile, the account may contain omissions, double-counting, or an unresolved classification or financing-flow problem.</p>
        </div>
    </x-ui.panel>

    <section class="mt-8 grid gap-6 lg:grid-cols-2" aria-label="Additional SHA concepts">
        <x-ui.panel title="Where did the money come from?" description="Financing scheme revenues extend the financing view.">
            <div class="flex items-start gap-4">
                <span class="flex size-11 shrink-0 items-center justify-center rounded-md bg-primary-soft font-mono text-sm font-bold text-primary-strong">FS</span>
                <p class="text-sm leading-6 text-muted"><strong class="font-semibold text-foreground">Sources of funding</strong> classify the revenues received by financing schemes, such as government domestic revenue, social insurance contributions, voluntary prepayments, and foreign transfers. FS supports the financing analysis but is not one of the three axes in the core triangle.</p>
            </div>
        </x-ui.panel>
        <x-ui.panel title="Current and capital are separate" description="Headline health expenditure usually refers to current health expenditure.">
            <p class="text-sm leading-6 text-muted">Current expenditure records health care consumed during the accounting period. Capital expenditure records assets used repeatedly or continuously for more than one year, such as buildings and major equipment. Keeping them separate prevents investment from being mistaken for care consumed in the period.</p>
        </x-ui.panel>
    </section>

    <section class="mt-8 rounded-panel border border-border bg-surface p-5 sm:p-6" aria-labelledby="worked-example">
        <div class="grid gap-6 lg:grid-cols-[minmax(0,0.7fr)_minmax(0,1.3fr)] lg:items-center">
            <div>
                <p class="text-xs font-bold uppercase tracking-[0.14em] text-primary">Worked example</p>
                <h2 id="worked-example" class="mt-2 text-xl font-semibold text-foreground">One outpatient visit</h2>
                <p class="mt-2 text-sm leading-6 text-muted">A payment can be described consistently without losing sight of the original transaction.</p>
            </div>
            <dl class="grid gap-3 sm:grid-cols-3">
                <div class="rounded-md bg-surface-muted p-4"><dt class="font-mono text-xs font-bold text-primary">HC.1.3</dt><dd class="mt-2 text-sm font-semibold text-foreground">Outpatient curative care</dd></div>
                <div class="rounded-md bg-surface-muted p-4"><dt class="font-mono text-xs font-bold text-primary">HP.3.1</dt><dd class="mt-2 text-sm font-semibold text-foreground">Medical practices</dd></div>
                <div class="rounded-md bg-surface-muted p-4"><dt class="font-mono text-xs font-bold text-primary">HF.1.1</dt><dd class="mt-2 text-sm font-semibold text-foreground">Governmental schemes</dd></div>
            </dl>
        </div>
    </section>

    <p class="mt-4 text-xs leading-5 text-muted">
        Framework reference: <a href="https://www.who.int/publications/i/item/9789240042551" target="_blank" rel="noopener noreferrer" class="font-medium text-primary underline-offset-2 hover:underline">A System of Health Accounts 2011: Revised Edition</a> (WHO, OECD, and Eurostat).
    </p>

    <section class="mt-8 flex flex-col justify-between gap-5 border-t border-border pt-6 sm:flex-row sm:items-center" aria-label="Further reading">
        <div>
            <h2 class="font-semibold text-foreground">Explore the vocabulary</h2>
            <p class="mt-1 text-sm text-muted">Browse the verified SHA 2011 codes currently supported by this application.</p>
        </div>
        <div class="flex flex-wrap gap-3">
            <x-ui.button :href="route('help.icha-codes')" variant="secondary">Browse ICHA codes</x-ui.button>
        </div>
    </section>

</x-app-layout>
