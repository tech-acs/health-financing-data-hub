@props(['active' => false])
<a {{ $attributes->merge(['href' => '#', 'role' => 'tab', 'aria-selected' => $active ? 'true' : 'false']) }} @class(['border-b-2 px-1 pb-3 text-sm font-medium whitespace-nowrap', 'border-primary font-semibold text-primary-strong' => $active, 'border-transparent text-muted hover:border-border hover:text-foreground' => ! $active])>{{ $slot }}</a>
