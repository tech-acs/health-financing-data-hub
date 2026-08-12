@props(['label', 'value', 'change' => null, 'tone' => 'neutral'])
<div {{ $attributes->merge(['class' => 'border-l-2 border-primary bg-surface px-4 py-4']) }}>
    <p class="text-xs font-semibold uppercase tracking-wider text-muted">{{ $label }}</p>
    <p class="mt-2 text-2xl font-semibold tracking-tight text-foreground">{{ $value }}</p>
    @if ($change)<p class="mt-1 text-xs text-muted">{{ $change }}</p>@endif
</div>
