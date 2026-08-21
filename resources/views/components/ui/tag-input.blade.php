@props(['label' => null, 'hint' => null, 'id' => null, 'disabled' => false, 'placeholder' => null, 'property' => null])
@php($isRequired = $attributes->has('required'))
<div {{ $attributes->only('class')->merge(['class' => '']) }}>
    @if ($label)<label @if ($id) for="{{ $id }}" @endif class="mb-1.5 block text-sm font-medium text-foreground">{{ $label }}@if ($isRequired) <span aria-hidden="true" class="text-danger">*</span><span class="sr-only">(required)</span>@endif</label>@endif
    <div @if ($isRequired) role="group" aria-required="true" @endif x-data="{
        property: @js($property),
        draft: '',
        add() {
            const value = this.draft.trim();
            const items = $wire.$get(this.property) ?? [];
            if (value && ! items.includes(value)) {
                $wire.$set(this.property, [...items, value]);
            }
            this.draft = '';
        },
        remove(index) {
            const items = $wire.$get(this.property) ?? [];
            const next = [...items];
            next.splice(index, 1);
            $wire.$set(this.property, next);
        },
        backspace() {
            const items = $wire.$get(this.property) ?? [];
            if (this.draft === '' && items.length) {
                this.remove(items.length - 1);
            }
        },
    }" class="flex flex-wrap items-center gap-2 rounded-md border border-border bg-surface px-3 py-2 focus-within:border-primary focus-within:ring-primary">
        <template x-for="(item, index) in $wire[property]" :key="item">
            <span class="inline-flex items-center gap-1 rounded-full bg-primary-soft px-2.5 py-1 text-xs font-semibold text-primary-strong">
                <span x-text="item"></span>
                <button type="button" @click="remove(index)" class="rounded-full p-0.5 hover:bg-primary/20 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" :aria-label="'Remove '+item"><x-ui.icon name="close" size="3.5" /></button>
            </span>
        </template>
        <input
            @if ($id) id="{{ $id }}" @endif
            type="text"
            x-model="draft"
            @keydown.enter.prevent="add()"
            @keydown.backspace="backspace()"
            @blur="add()"
            @disabled($disabled)
            :placeholder="($wire[property] ?? []).length ? '' : @js($placeholder ?? 'Type and press Enter')"
            class="min-w-28 flex-1 border-0 bg-transparent p-0 text-sm text-foreground placeholder:text-muted/70 focus:ring-0"
        />
    </div>
    @if ($hint)
        <p class="mt-1 text-xs leading-5 text-muted">{{ $hint }}</p>
    @endif
</div>
