@props(['title', 'description' => null, 'closeUrl' => null, 'closeAction' => null, 'size' => 'xl', 'focusTrap' => false])

@php
    $widths = [
        'md' => 'sm:max-w-md',
        'lg' => 'sm:max-w-lg',
        'xl' => 'sm:max-w-xl',
        '2xl' => 'sm:max-w-2xl',
        '3xl' => 'sm:max-w-3xl',
    ];
@endphp

<div
    class="fixed !mt-0 inset-0 z-50 flex items-end justify-center bg-foreground/40 p-0 sm:items-center sm:p-6"
    role="dialog"
    aria-modal="true"
    aria-labelledby="{{ $attributes->get('id', 'modal-title') }}"
    tabindex="-1"
    @if ($focusTrap) x-data x-trap.inert.noscroll="true" x-init="$nextTick(() => $el.querySelector('[aria-label=\'Close dialog\']')?.focus())" @endif
    @if ($closeAction) wire:keydown.escape="{{ $closeAction }}" wire:click.self="{{ $closeAction }}" @endif
>
    <div class="max-h-[90vh] w-full overflow-y-auto rounded-t-lg border border-border bg-surface shadow-xl {{ $widths[$size] ?? $widths['xl'] }} sm:rounded-lg">
        <div class="flex items-start justify-between gap-4 border-b border-border px-5 py-4">
            <div>
                <h2 id="{{ $attributes->get('id', 'modal-title') }}" class="text-base font-semibold text-foreground">{{ $title }}</h2>
                @if ($description)<p class="mt-1 text-sm text-muted">{{ $description }}</p>@endif
            </div>
            @if ($closeUrl)
                <a href="{{ $closeUrl }}" wire:navigate aria-label="Close dialog" class="rounded-md p-2 text-muted hover:bg-surface-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"><x-ui.icon name="close" size="4" /></a>
            @elseif ($closeAction)
                <button type="button" wire:click="{{ $closeAction }}" aria-label="Close dialog" class="rounded-md p-2 text-muted hover:bg-surface-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"><x-ui.icon name="close" size="4" /></button>
            @endif
        </div>
        <div class="p-5">{{ $slot }}</div>
    </div>
</div>
