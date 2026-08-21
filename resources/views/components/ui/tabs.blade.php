@props(['active' => null])
<div role="tablist" {{ $attributes->merge(['class' => 'mb-4 flex gap-5 overflow-x-auto border-b border-border']) }}>{{ $slot }}</div>
