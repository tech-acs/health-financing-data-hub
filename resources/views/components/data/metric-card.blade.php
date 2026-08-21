@props(['label', 'value', 'change' => null, 'tone' => 'neutral', 'href' => null])
@if ($href)
    <a href="{{ $href }}" wire:navigate {{ $attributes->merge(['class' => 'block border-l-2 border-primary bg-surface px-4 py-4 transition-colors hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary']) }}>
@else
    <div {{ $attributes->merge(['class' => 'border-l-2 border-primary bg-surface px-4 py-4']) }}>
@endif
    <p class="text-xs font-semibold uppercase tracking-wider text-muted">{{ $label }}</p>
    <p class="mt-2 text-2xl font-semibold tracking-tight text-foreground">{{ $value }}</p>
    @if ($change)<p class="mt-1 text-xs text-muted">{{ $change }}</p>@endif
@if ($href)
    </a>
@else
    </div>
@endif