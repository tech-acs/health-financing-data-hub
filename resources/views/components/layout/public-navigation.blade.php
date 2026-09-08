<nav class="hidden items-center gap-5 text-sm text-muted lg:flex" aria-label="Public site navigation">
    <a href="{{ url('/') }}" wire:navigate wire:current.exact="font-semibold underline underline-offset-4" class="rounded-md px-2 py-1 hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Home</a>
    @foreach ($modules as $module)
        <a href="{{ route($module['route']) }}" wire:navigate wire:current.exact="font-semibold underline underline-offset-4" class="rounded-md px-2 py-1 hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">{{ $module['label'] }}</a>
    @endforeach
</nav>
