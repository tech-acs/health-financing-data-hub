@props(['padding' => true])

<section {{ $attributes->merge(['class' => 'rounded-panel border border-border bg-surface '.($padding ? 'p-5 sm:p-6' : '')]) }}>
    {{ $slot }}
</section>
