@props(['variant' => 'primary', 'size' => 'md', 'type' => 'button', 'href' => null, 'navigate' => true])

@php
    $variants = [
        'primary' => 'bg-primary text-white hover:bg-primary-strong border-primary',
        'secondary' => 'bg-surface text-foreground hover:bg-surface-muted border-border',
        'quiet' => 'bg-transparent text-muted hover:bg-surface-muted hover:text-foreground border-transparent',
        'info' => 'bg-info text-white hover:bg-info/90 border-info',
        'danger' => 'bg-danger text-white hover:bg-red-800 border-danger',
    ];
    $sizes = [
        'compact' => 'min-h-8 whitespace-nowrap px-2.5 py-1 text-xs',
        'sm' => 'px-3 py-1.5 text-xs',
        'md' => 'px-4 py-2 text-sm',
        'lg' => 'px-5 py-2.5 text-sm',
    ];
@endphp

@php($tag = $href ? 'a' : 'button')
@php($isInternalHref = $href && (str_starts_with($href, '/') || str_starts_with($href, url('/'))))

<{{ $tag }} @if ($href) href="{{ $href }}" @else type="{{ $type }}" @endif @if ($isInternalHref && $navigate && ! $attributes->has('wire:navigate')) wire:navigate @endif {{ $attributes->merge(['class' => 'inline-flex min-h-10 items-center justify-center gap-2 rounded-md border font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 '.$variants[$variant].' '.$sizes[$size]]) }}>
    {{ $slot }}
</{{ $tag }}>
