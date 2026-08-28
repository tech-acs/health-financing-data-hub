@props(['items' => []])
@if (count($items))
    <nav aria-label="Breadcrumb" class="mb-5"><ol class="flex flex-wrap items-center gap-2 text-xs text-muted">
        @foreach ($items as $item)
            @if (! $loop->last)<li><a href="{{ $item['url'] ?? '#' }}" wire:navigate class="hover:text-primary">{{ $item['label'] }}</a><span class="ml-2 text-border" aria-hidden="true">/</span></li>@else<li aria-current="page" class="font-medium text-foreground">{{ $item['label'] }}</li>@endif
        @endforeach
    </ol></nav>
@endif
