@props(['variant' => 'info', 'title' => null])

@php($colors = ['info' => 'border-blue-200 bg-blue-50 text-info', 'success' => 'border-emerald-200 bg-emerald-50 text-success', 'warning' => 'border-amber-200 bg-amber-50 text-warning', 'danger' => 'border-red-200 bg-red-50 text-danger'])
<div role="status" {{ $attributes->merge(['class' => 'rounded-md border px-4 py-3 text-sm '.$colors[$variant]]) }}>
    @if ($title)<p class="font-semibold">{{ $title }}</p>@endif
    <div class="{{ $title ? 'mt-1' : '' }}">{{ $slot }}</div>
</div>
