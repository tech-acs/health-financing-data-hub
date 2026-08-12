@props(['eyebrow' => null, 'title', 'description' => null])
<div class="flex flex-col justify-between gap-5 border-b border-border pb-6 sm:flex-row sm:items-end">
    <div>
        @if ($eyebrow)<p class="mb-2 text-xs font-bold uppercase tracking-[0.15em] text-primary">{{ $eyebrow }}</p>@endif
        <h1 class="text-2xl font-semibold tracking-tight text-foreground sm:text-3xl">{{ $title }}</h1>
        @if ($description)<p class="mt-2 max-w-2xl text-sm leading-6 text-muted">{{ $description }}</p>@endif
    </div>
    @isset($actions)<div class="shrink-0">{{ $actions }}</div>@endisset
</div>
