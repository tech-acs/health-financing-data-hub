@props(['active' => null])
<div role="tablist" {{ $attributes->merge(['class' => 'flex gap-5 overflow-x-auto border-b border-border']) }}>{{ $slot }}</div>
