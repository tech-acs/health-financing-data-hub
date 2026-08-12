@props(['title' => null, 'description' => null])

<section {{ $attributes->merge(['class' => 'rounded-panel border border-border bg-surface']) }}>
    @if ($title || $description || isset($actions))
        <header class="flex flex-wrap items-start justify-between gap-4 border-b border-border px-5 py-4 sm:px-6">
            <div>
                @if ($title)<h2 class="text-base font-semibold text-foreground">{{ $title }}</h2>@endif
                @if ($description)<p class="mt-1 text-sm text-muted">{{ $description }}</p>@endif
            </div>
            @isset($actions)<div>{{ $actions }}</div>@endisset
        </header>
    @endif
    <div class="{{ ($title || $description || isset($actions)) ? 'p-5 sm:p-6' : '' }}">{{ $slot }}</div>
</section>
