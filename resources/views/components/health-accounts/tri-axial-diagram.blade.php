<figure aria-labelledby="tri-axial-title" aria-describedby="tri-axial-caption" {{ $attributes->merge(['class' => 'overflow-hidden rounded-panel border border-border bg-surface']) }}>
    <div class="border-b border-border bg-surface-muted px-5 py-4 sm:px-6">
        <p class="text-xs font-bold uppercase tracking-[0.14em] text-primary">The core accounting identity</p>
        <h2 id="tri-axial-title" class="mt-1 text-lg font-semibold text-foreground">One expenditure, three connected views</h2>
    </div>

    <div class="p-5 sm:p-6">
        <div class="grid gap-4 md:hidden">
            <div class="rounded-md border border-border bg-background p-4">
                <x-ui.badge variant="info">HC</x-ui.badge>
                <p class="mt-3 font-semibold text-foreground">Consumption: health care functions</p>
                <p class="mt-1 text-sm leading-6 text-muted">What kind of health care goods or services were consumed?</p>
            </div>
            <div class="flex justify-center text-primary" aria-hidden="true"><x-ui.icon name="chevron-down" size="5" /></div>
            <div class="rounded-md border border-border bg-background p-4">
                <x-ui.badge variant="success">HP</x-ui.badge>
                <p class="mt-3 font-semibold text-foreground">Provision: health care providers</p>
                <p class="mt-1 text-sm leading-6 text-muted">Which provider delivered those goods or services?</p>
            </div>
            <div class="flex justify-center text-primary" aria-hidden="true"><x-ui.icon name="chevron-down" size="5" /></div>
            <div class="rounded-md border border-border bg-background p-4">
                <x-ui.badge variant="warning">HF</x-ui.badge>
                <p class="mt-3 font-semibold text-foreground">Financing: financing schemes</p>
                <p class="mt-1 text-sm leading-6 text-muted">Through which financing arrangement was the care paid for?</p>
            </div>
            <div class="rounded-md border border-primary/40 bg-primary-soft/40 p-4 text-center">
                <p class="text-xs font-bold uppercase tracking-[0.14em] text-primary-strong">Balance check</p>
                <p class="mt-2 font-mono text-sm font-semibold text-foreground">Total HC = Total HP = Total HF</p>
                <p class="mt-1 text-xs leading-5 text-muted">The classifications differ, but their current expenditure totals must reconcile.</p>
            </div>
        </div>

        <div class="relative hidden h-[430px] md:block" aria-hidden="true">
            <svg class="absolute inset-0 size-full" viewBox="0 0 800 430" fill="none">
                <path d="M400 132 118 350h564L400 132Z" class="fill-primary-soft/40 stroke-primary" stroke-width="2" />
            </svg>

            <div class="absolute left-1/2 top-3 w-72 -translate-x-1/2 rounded-md border border-border bg-surface p-4 text-center shadow-sm">
                <x-ui.badge variant="info">HC</x-ui.badge>
                <p class="mt-2 font-semibold text-foreground">Consumption</p>
                <p class="mt-1 text-sm text-muted">Health care functions</p>
                <p class="mt-2 text-xs leading-5 text-muted">What goods or services were consumed?</p>
            </div>

            <div class="absolute bottom-3 left-3 w-72 rounded-md border border-border bg-surface p-4 text-center shadow-sm">
                <x-ui.badge variant="warning">HF</x-ui.badge>
                <p class="mt-2 font-semibold text-foreground">Financing</p>
                <p class="mt-1 text-sm text-muted">Financing schemes</p>
                <p class="mt-2 text-xs leading-5 text-muted">Through which arrangement was care paid for?</p>
            </div>

            <div class="absolute bottom-3 right-3 w-72 rounded-md border border-border bg-surface p-4 text-center shadow-sm">
                <x-ui.badge variant="success">HP</x-ui.badge>
                <p class="mt-2 font-semibold text-foreground">Provision</p>
                <p class="mt-1 text-sm text-muted">Health care providers</p>
                <p class="mt-2 text-xs leading-5 text-muted">Who delivered the goods or services?</p>
            </div>

            <div class="absolute left-1/2 top-[205px] w-60 -translate-x-1/2 rounded-md border border-primary bg-surface px-5 py-3 text-center shadow-sm">
                <span class="block text-xs font-bold uppercase tracking-[0.14em] text-primary-strong">Balance check</span>
                <span class="mt-2 block font-mono text-sm font-semibold text-foreground">Total HC = Total HP = Total HF</span>
            </div>
        </div>
    </div>

    <figcaption id="tri-axial-caption" class="border-t border-border bg-surface-muted px-5 py-4 text-sm leading-6 text-muted sm:px-6">
        SHA 2011 classifies each current health expenditure transaction along all three axes. The axes are different views, not identical categories: their distributions can differ, but the total current health expenditure must reconcile across consumption, provision, and financing.
    </figcaption>
</figure>
