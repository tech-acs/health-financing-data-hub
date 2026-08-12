@props(['variant' => 'primary', 'size' => 'md', 'type' => 'button'])

@php
    $variants = [
        'primary' => 'bg-primary text-white hover:bg-primary-strong border-primary',
        'secondary' => 'bg-surface text-foreground hover:bg-surface-muted border-border',
        'quiet' => 'bg-transparent text-muted hover:bg-surface-muted hover:text-foreground border-transparent',
        'danger' => 'bg-danger text-white hover:bg-red-800 border-danger',
    ];
    $sizes = ['sm' => 'px-3 py-1.5 text-xs', 'md' => 'px-4 py-2 text-sm', 'lg' => 'px-5 py-2.5 text-sm'];
@endphp

<button type="{{ $type }}" {{ $attributes->merge(['class' => 'inline-flex items-center justify-center gap-2 rounded-md border font-semibold transition-colors disabled:cursor-not-allowed disabled:opacity-50 '.$variants[$variant].' '.$sizes[$size]]) }}>
    {{ $slot }}
</button>
