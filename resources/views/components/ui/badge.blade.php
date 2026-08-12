@props(['variant' => 'neutral'])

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

<span {{ $attributes->merge(['class' => 'inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold '.$variants[$variant]]) }}>
    {{ $slot }}
</span>
