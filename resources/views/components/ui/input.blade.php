@props(['label' => null, 'hint' => null, 'error' => null, 'disabled' => false])
@php
    $fieldId = $attributes->get('id');
    $wireModel = $attributes->whereStartsWith('wire:model')->first();
    $fieldError = $error ?: ($wireModel && isset($errors) ? $errors->first($wireModel) : null);
    $describedBy = $fieldId && ($hint || $fieldError) ? $fieldId.'-hint' : null;
    $isRequired = $attributes->has('required') && $wireModel;
@endphp
<div {{ $attributes->only('class')->merge(['class' => '']) }}>
    @if ($label)<label @if ($fieldId) for="{{ $fieldId }}" @endif class="mb-1.5 block text-sm font-medium text-foreground">{{ $label }}@if ($isRequired) <span aria-hidden="true" class="text-danger">*</span><span class="sr-only">(required)</span>@endif</label>@endif
    <input @disabled($disabled) @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif {{ $attributes->except(['class', 'aria-describedby'])->merge(['class' => 'block min-h-10 w-full rounded-md border border-border bg-surface px-3 py-2 text-sm text-foreground placeholder:text-muted/70 focus:border-primary focus:ring-primary disabled:bg-surface-muted']) }}>
    @if ($hint || $fieldError)
        <p @if ($fieldId) id="{{ $fieldId }}-hint" @endif @if ($fieldError) role="alert" @endif class="mt-1 text-xs leading-5 {{ $fieldError ? 'text-danger' : 'text-muted' }}">{{ $fieldError ?: $hint }}</p>
    @endif
</div>
