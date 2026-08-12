<div {{ $attributes->merge(['class' => 'overflow-hidden rounded-panel border border-border bg-surface']) }}>
    <div class="overflow-x-auto">{{ $slot }}</div>
</div>
