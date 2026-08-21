@props(['title', 'description' => null, 'icon' => null])
<div {{ $attributes->merge(['class' => 'flex flex-col items-center justify-center border border-dashed border-border px-6 py-14 text-center']) }}>
    <div class="mb-4 flex size-11 items-center justify-center rounded-full bg-primary-soft text-primary"><x-ui.icon :name="$icon ?? 'sources'" size="5" /></div>
    <h3 class="text-sm font-semibold text-foreground">{{ $title }}</h3>
    @if ($description)<p class="mt-1 max-w-md text-sm text-muted">{{ $description }}</p>@endif
    @isset($action)<div class="mt-5">{{ $action }}</div>@endisset
</div>
