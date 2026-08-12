@props(['class' => 'h-4 w-full'])
<div aria-hidden="true" {{ $attributes->merge(['class' => 'animate-pulse rounded bg-surface-muted '.$class]) }}></div>
