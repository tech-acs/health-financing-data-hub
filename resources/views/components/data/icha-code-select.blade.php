@props([
    'label' => 'ICHA code',
    'codes' => [],
    'model',
    'value' => '',
    'disabled' => false,
    'hint' => null,
])

@php
    $fieldId = $attributes->get('id', 'icha-code');
    $codeOptions = collect($codes)->map(fn ($code): array => [
        'code' => $code->code,
        'title' => $code->title,
        'level' => $code->level,
    ])->values()->all();
@endphp

<div
    {{ $attributes->merge(['class' => '']) }}
    x-data="{
        open: false,
        search: '',
        selected: @js($value),
        activeIndex: 0,
        codes: @js($codeOptions),
        get filteredCodes() {
            const query = this.search.trim().toLowerCase();

            return query === ''
                ? this.codes
                : this.codes.filter((item) => (item.code + ' ' + item.title).toLowerCase().includes(query));
        },
        selectedCode() {
            return this.codes.find((item) => item.code === this.selected) ?? null;
        },
        openList() {
            if ({{ $disabled ? 'true' : 'false' }}) return;

            this.open = true;
            this.activeIndex = Math.max(0, this.filteredCodes.findIndex((item) => item.code === this.selected));
            this.$nextTick(() => this.$refs.search.focus());
        },
        closeList() {
            this.open = false;
            this.search = '';
        },
        moveActive(step) {
            if (this.filteredCodes.length === 0) return;

            this.activeIndex = (this.activeIndex + step + this.filteredCodes.length) % this.filteredCodes.length;
        },
        choose(item) {
            this.selected = item.code;
            this.$wire.set('{{ $model }}', item.code);
            this.closeList();
        },
    }"
    x-init="$watch('$wire.{{ $model }}', (value) => selected = value || '')"
    @click.outside="closeList()"
    @keydown.escape.window="closeList()"
>
    <label for="{{ $fieldId }}" class="mb-1.5 block text-sm font-medium text-foreground">{{ $label }}</label>
    <div class="relative">
        <button
            id="{{ $fieldId }}"
            type="button"
            class="flex min-h-10 w-full items-center justify-between gap-3 rounded-md border border-border bg-surface px-3 py-2 text-left text-sm text-foreground focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary disabled:cursor-not-allowed disabled:opacity-60"
            role="combobox"
            aria-haspopup="listbox"
            aria-controls="{{ $fieldId }}-listbox"
            @if ($hint) aria-describedby="{{ $fieldId }}-hint" @endif
            :aria-expanded="open"
            @click="open ? closeList() : openList()"
            @keydown.enter.prevent="open ? closeList() : openList()"
            @keydown.arrow-down.prevent="open ? moveActive(1) : openList()"
            @keydown.arrow-up.prevent="open ? moveActive(-1) : openList()"
            @keydown.tab="closeList()"
            @disabled($disabled)
        >
            <span class="min-w-0 truncate">
                <template x-if="selectedCode()">
                    <span><span class="font-mono text-xs text-muted" x-text="selectedCode().code"></span><span class="mx-1 text-muted">·</span><span x-text="selectedCode().title"></span></span>
                </template>
                <template x-if="! selectedCode()">
                    <span class="text-muted">Select a reference code</span>
                </template>
            </span>
            <x-ui.icon name="chevron-down" size="4" class="text-muted" />
        </button>

        <div
            x-cloak
            x-show="open"
            id="{{ $fieldId }}-listbox"
            class="absolute z-30 mt-1 max-h-80 w-full overflow-hidden rounded-md border border-border bg-surface shadow-[0_12px_32px_rgba(27,43,39,0.12)]"
            role="listbox"
            aria-label="{{ $label }} options"
        >
            <div class="border-b border-border p-2">
                <label for="{{ $fieldId }}-search" class="sr-only">Search ICHA codes</label>
                <input
                    id="{{ $fieldId }}-search"
                    x-ref="search"
                    x-model="search"
                    type="search"
                    placeholder="Search code or title"
                    class="block min-h-9 w-full rounded-md border-border bg-surface-muted px-3 py-1.5 text-sm text-foreground placeholder:text-muted/70 focus:border-primary focus:ring-primary"
                    @keydown.arrow-down.prevent="moveActive(1)"
                    @keydown.arrow-up.prevent="moveActive(-1)"
                    @keydown.enter.prevent="filteredCodes[activeIndex] && choose(filteredCodes[activeIndex])"
                />
            </div>
            <div class="max-h-64 overflow-y-auto p-1">
                <template x-for="(item, index) in filteredCodes" :key="item.code">
                    <button
                        type="button"
                        class="flex w-full items-start gap-2 rounded-md px-2 py-2 text-left text-sm hover:bg-surface-muted focus:outline-none focus:ring-2 focus:ring-primary"
                        :class="{ 'bg-primary-soft': item.code === selected, 'ring-2 ring-primary': index === activeIndex }"
                        :style="{ paddingLeft: `${0.5 + Math.max(0, item.level - 1) * 1.1}rem` }"
                        role="option"
                        :aria-selected="item.code === selected"
                        @mouseenter="activeIndex = index"
                        @click="choose(item)"
                    >
                        <span class="mt-0.5 h-4 shrink-0 border-l-2 border-border" aria-hidden="true"></span>
                        <span class="min-w-0">
                            <span class="block font-mono text-xs text-muted" x-text="item.code"></span>
                            <span class="mt-0.5 block text-foreground" x-text="item.title"></span>
                        </span>
                    </button>
                </template>
                <p x-show="filteredCodes.length === 0" class="px-3 py-4 text-sm text-muted">No ICHA codes match your search.</p>
            </div>
        </div>
    </div>
    @if ($hint)
        <p @if ($fieldId) id="{{ $fieldId }}-hint" @endif class="mt-1 text-xs leading-5 text-muted">{{ $hint }}</p>
    @endif
</div>
