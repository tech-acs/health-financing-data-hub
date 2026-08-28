@props(['label' => null, 'hint' => null, 'id' => null, 'property', 'groups' => []])
@php
    $fieldError = isset($errors) ? $errors->first($property) : null;
    $describedBy = $id && ($hint || $fieldError) ? $id.'-hint' : null;
    $isRequired = $attributes->has('required');
    $options = collect($groups)->flatten(1)->values()->all();
@endphp
<div {{ $attributes->only('class')->merge(['class' => '']) }}>
    @if ($label)<label @if ($id) for="{{ $id }}" @endif class="mb-1.5 block text-sm font-medium text-foreground">{{ $label }}@if ($isRequired) <span aria-hidden="true" class="text-danger">*</span><span class="sr-only">(required)</span>@endif</label>@endif
    <div
        x-data="{
            open: false,
            search: '',
            property: @js($property),
            options: @js($options),
            selected() { return $wire.$get(this.property) ?? []; },
            filteredOptions() {
                const search = this.search.trim().toLowerCase();
                return this.options.filter((option) => ! this.selected().includes(option.value) && (! search || option.label.toLowerCase().includes(search) || (option.group ?? '').toLowerCase().includes(search)));
            },
            isSelected(value) { return this.selected().includes(value); },
            labelFor(value) { return this.options.find((option) => option.value === value)?.label ?? value; },
            toggle(value) {
                const selected = this.selected();
                $wire.$set(this.property, selected.includes(value) ? selected.filter((item) => item !== value) : [...selected, value]);
                this.search = '';
            },
            remove(value) { $wire.$set(this.property, this.selected().filter((item) => item !== value)); },
        }"
        x-on:click.outside="open = false"
        class="relative"
    >
        <div x-on:click="open = true" @if ($isRequired) role="group" aria-required="true" @endif class="flex min-h-10 w-full flex-wrap items-center gap-2 rounded-md border border-border bg-surface px-3 py-1.5 text-left text-sm text-foreground focus-within:border-primary focus-within:ring-2 focus-within:ring-primary">
            <template x-for="value in selected()" :key="value">
                <span class="inline-flex items-center gap-1 rounded-full bg-primary-soft px-2.5 py-1 text-xs font-semibold text-primary-strong">
                    <span x-text="labelFor(value)"></span>
                    <button type="button" x-on:click.stop="remove(value)" class="rounded-full p-0.5 hover:bg-primary/20 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" :aria-label="'Remove '+labelFor(value)"><x-ui.icon name="close" size="3.5" /></button>
                </span>
            </template>
            <button
                type="button"
                id="{{ $id }}"
                x-on:click.stop="open = ! open"
                x-bind:aria-expanded="open.toString()"
                aria-haspopup="listbox"
                aria-controls="{{ $id }}-options"
                aria-label="Open {{ strtolower($label ?? 'options') }} options"
                @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif
                class="ml-auto inline-flex min-h-6 shrink-0 items-center text-left text-sm text-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
            >
                <x-ui.icon name="chevron-down" size="4" class="text-muted" />
            </button>
        </div>
        <div x-show="open" x-cloak id="{{ $id }}-options" role="listbox" aria-multiselectable="true" class="absolute z-30 mt-1 max-h-80 w-full overflow-y-auto rounded-md border border-border bg-surface p-2 shadow-lg" style="display: none">
            <input type="search" x-model="search" x-on:keydown.escape="open = false" placeholder="Search options" aria-label="Search {{ strtolower($label ?? 'options') }}" class="mb-2 block min-h-9 w-full rounded-md border-border bg-surface-muted px-3 py-1.5 text-sm text-foreground focus:border-primary focus:ring-primary" />
            @foreach ($groups as $group => $groupOptions)
                @if ($group !== '')<p class="px-2 pb-1 pt-2 text-xs font-semibold uppercase tracking-wider text-muted">{{ $group }}</p>@endif
                @foreach ($groupOptions as $option)
                    <button type="button" role="option" x-show="filteredOptions().some((option) => option.value === @js($option['value']))" x-on:click="toggle(@js($option['value']))" x-bind:aria-selected="isSelected(@js($option['value'])).toString()" class="flex w-full items-center rounded-md px-2 py-2 text-left text-sm text-foreground hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                        <span @if ($group !== '') class="pl-4" @endif>{{ $option['label'] }}</span>
                    </button>
                @endforeach
            @endforeach
            <p x-show="filteredOptions().length === 0" class="px-2 py-2 text-sm text-muted">No matching options.</p>
        </div>
    </div>
    @if ($hint || $fieldError)<p @if ($id) id="{{ $id }}-hint" @endif @if ($fieldError) role="alert" @endif class="mt-1 text-xs leading-5 {{ $fieldError ? 'text-danger' : 'text-muted' }}">{{ $fieldError ?: $hint }}</p>@endif
</div>
