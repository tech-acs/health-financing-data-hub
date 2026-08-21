@props(['label' => 'More actions'])

@php($menuId = 'action-menu-'.\Illuminate\Support\Str::random(8))

<div
    x-data="{
        open: false,
        menuId: '{{ $menuId }}',
        toggle() {
            this.open = ! this.open;
            if (this.open) {
                this.$nextTick(() => this.positionMenu());
            }
        },
        close() {
            this.open = false;
        },
        positionMenu() {
            const trigger = this.$refs.trigger.getBoundingClientRect();
            const menu = this.$refs.menu;
            const width = Math.max(menu.offsetWidth, 176);
            const left = Math.min(trigger.right - width, window.innerWidth - width - 16);
            menu.style.top = `${trigger.bottom + 8}px`;
            menu.style.left = `${Math.max(16, left)}px`;
        },
        moveFocus(event) {
            const items = [...this.$refs.menu.querySelectorAll('[role=menuitem]:not([aria-disabled=true])')];
            if (!items.length) return;
            const current = items.indexOf(document.activeElement);
            const next = event.key === 'ArrowDown'
                ? (current + 1) % items.length
                : (current - 1 + items.length) % items.length;
            event.preventDefault();
            items[next].focus();
        }
    }"
    x-on:click.outside="close()"
    x-on:resize.window="if (open) positionMenu()"
    class="relative inline-flex"
>
    <button
        x-ref="trigger"
        type="button"
        aria-label="{{ $label }}"
        aria-haspopup="menu"
        x-bind:aria-expanded="open.toString()"
        aria-controls="{{ $menuId }}"
        x-on:click="toggle()"
        x-on:keydown.escape.prevent="close(); $refs.trigger.focus()"
        x-on:keydown.arrow-down.prevent="if (!open) toggle(); $nextTick(() => $refs.menu.querySelector('[role=menuitem]')?.focus())"
        class="inline-flex min-h-8 min-w-8 items-center justify-center rounded-md border border-border bg-surface px-2 text-muted transition-colors hover:bg-surface-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2"
    >
        <x-ui.icon name="more-horizontal" size="4" />
    </button>

    <template x-teleport="body">
        <div
            x-ref="menu"
            id="{{ $menuId }}"
            x-cloak
            x-show="open"
            x-on:keydown.escape.prevent="close(); $refs.trigger.focus()"
            x-on:keydown.arrow-down="moveFocus($event)"
            x-on:keydown.arrow-up="moveFocus($event)"
            x-on:click.stop
            role="menu"
            aria-label="{{ $label }}"
            class="fixed z-[60] min-w-44 rounded-md border border-border bg-surface p-1 shadow-lg"
            style="display: none"
        >
            {{ $slot }}
        </div>
    </template>
</div>
