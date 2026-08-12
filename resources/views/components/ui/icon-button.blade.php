@props(['label', 'variant' => 'quiet'])

<button type="button" aria-label="{{ $label }}" title="{{ $label }}" {{ $attributes->merge(['class' => 'inline-flex size-9 items-center justify-center rounded-md border border-transparent text-muted transition-colors hover:bg-surface-muted hover:text-foreground '.$variant]) }}>
    {{ $slot }}
</button>
