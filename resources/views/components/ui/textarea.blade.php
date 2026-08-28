@props(['label' => null, 'hint' => null, 'error' => null])
@php
    $fieldId = $attributes->get('id');
    $wireModel = $attributes->get('wire:model') ?? $attributes->get('wire:model.live') ?? $attributes->get('wire:model.live.debounce.300ms');
    $fieldError = $error ?: ($wireModel && isset($errors) ? $errors->first($wireModel) : null);
    $describedBy = $fieldId && ($hint || $fieldError) ? $fieldId.'-hint' : null;
    $isRequired = $attributes->has('required') && ($attributes->has('wire:model') || $attributes->has('wire:model.live') || $attributes->has('wire:model.live.debounce.300ms'));
@endphp
<div {{ $attributes->only('class')->merge(['class' => '']) }}>
    @if ($label)<label @if ($fieldId) for="{{ $fieldId }}" @endif class="mb-1.5 block text-sm font-medium text-foreground">{{ $label }}@if ($isRequired) <span aria-hidden="true" class="text-danger">*</span><span class="sr-only">(required)</span>@endif</label>@endif
    <textarea @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif {{ $attributes->except(['class', 'aria-describedby'])->merge(['class' => 'block w-full rounded-md border-border bg-surface px-3 py-2 text-sm text-foreground placeholder:text-muted/70 focus:border-primary focus:ring-primary']) }}>{{ $slot }}</textarea>
    @if ($hint || $fieldError)
        <p @if ($fieldId) id="{{ $fieldId }}-hint" @endif @if ($fieldError) role="alert" @endif class="mt-1 text-xs leading-5 {{ $fieldError ? 'text-danger' : 'text-muted' }}">{{ $fieldError ?: $hint }}</p>
    @endif
</div>
