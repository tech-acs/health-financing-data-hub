@props(['active' => false])
<a href="{{ $attributes->get('href', '#') }}" role="tab" aria-selected="{{ $active ? 'true' : 'false' }}" @class(['border-b-2 px-1 pb-3 text-sm font-semibold whitespace-nowrap', 'border-primary text-primary-strong' => $active, 'border-transparent text-muted hover:border-border hover:text-foreground' => ! $active])>{{ $slot }}</a>
