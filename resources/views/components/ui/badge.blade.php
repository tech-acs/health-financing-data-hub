@props(['variant' => 'neutral', 'size' => 'default'])

@php
    $variants = [
        'neutral' => 'bg-surface-muted text-muted',
        'success' => 'bg-emerald-50 text-success',
        'warning' => 'bg-amber-50 text-warning',
        'danger' => 'bg-red-50 text-danger',
        'info' => 'bg-blue-50 text-info',
        'primary' => 'bg-primary-soft text-primary-strong',
    ];
@endphp

@php($sizes = ['default' => 'px-2.5 py-1 leading-4', 'compact' => 'px-2 py-0.5 leading-4'])

<span {{ $attributes->merge(['class' => 'inline-flex shrink-0 items-center whitespace-nowrap gap-1.5 rounded-full text-xs font-semibold '.$sizes[$size].' '.$variants[$variant]]) }}>
    {{ $slot }}
</span>
