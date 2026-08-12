@props(['placeholder' => 'Search'])
<div class="relative flex-1 min-w-[220px]">
    <label for="{{ $attributes->get('id', 'search') }}" class="sr-only">{{ $placeholder }}</label>
    <svg class="pointer-events-none absolute left-3 top-2.5 size-4 text-muted" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="m20 20-4-4"></path></svg>
    <input type="search" placeholder="{{ $placeholder }}" {{ $attributes->except('id')->merge(['id' => 'search', 'class' => 'block w-full rounded-md border-border bg-surface py-2 pl-9 pr-3 text-sm text-foreground placeholder:text-muted/70 focus:border-primary focus:ring-primary']) }}>
</div>
