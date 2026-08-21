@props(['label' => null, 'hint' => null, 'error' => null, 'disabled' => false])
@php
    $fieldId = $attributes->get('id');
    $describedBy = $fieldId && ($hint || $error) ? $fieldId.'-hint' : null;
    $isRequired = $attributes->has('required') && ($attributes->has('wire:model') || $attributes->has('wire:model.live') || $attributes->has('wire:model.live.debounce.300ms'));
@endphp
<div {{ $attributes->only('class')->merge(['class' => '']) }}>
    @if ($label)<label @if ($fieldId) for="{{ $fieldId }}" @endif class="mb-1.5 block text-sm font-medium text-foreground">{{ $label }}@if ($isRequired) <span aria-hidden="true" class="text-danger">*</span><span class="sr-only">(required)</span>@endif</label>@endif
    <input @disabled($disabled) @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif {{ $attributes->except(['class', 'aria-describedby'])->merge(['class' => 'block min-h-10 w-full rounded-md border-border bg-surface px-3 py-2 text-sm text-foreground placeholder:text-muted/70 focus:border-primary focus:ring-primary disabled:bg-surface-muted']) }}>
    @if ($hint || $error)
        <p @if ($fieldId) id="{{ $fieldId }}-hint" @endif @if ($error) role="alert" @endif class="mt-1 text-xs leading-5 {{ $error ? 'text-danger' : 'text-muted' }}">{{ $error ?: $hint }}</p>
    @endif
</div>
