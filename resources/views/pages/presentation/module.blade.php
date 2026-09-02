<x-public-layout>
    <section class="mx-auto max-w-7xl px-5 py-16 sm:px-8 lg:px-10 lg:py-24">
        <p class="text-xs font-bold uppercase tracking-[0.18em] text-primary">Last Mile / Analytics &amp; Publication</p>
        <h1 class="mt-4 max-w-3xl text-4xl font-semibold tracking-tight text-foreground sm:text-5xl">{{ $module['label'] }}</h1>
        <p class="mt-5 max-w-2xl text-lg leading-8 text-muted">{{ $module['description'] }}</p>
        <div class="mt-10 max-w-2xl rounded-panel border border-border bg-surface p-6">
            <x-ui.badge variant="info">Governed presentation surface</x-ui.badge>
            @if ($evidence->available)
                <p class="mt-4 text-sm leading-6 text-muted">Featured package(s): <span class="font-semibold text-foreground">{{ collect($evidence->packages)->pluck('version')->join(', ') }}</span>. {{ count($evidence->items) }} eligible output(s) are available for this audience.</p>
            @else
                <p class="mt-4 text-sm leading-6 text-muted">{{ $evidence->reason }}</p>
            @endif
            @if ($evidence->unavailableReasons !== [])
                <ul class="mt-4 list-disc space-y-2 pl-5 text-sm text-muted">
                    @foreach ($evidence->unavailableReasons as $reason)
                        <li>{{ $reason }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    </section>
</x-public-layout>
