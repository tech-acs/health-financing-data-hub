@props(['label' => null, 'hint' => null, 'error' => null, 'disabled' => false])
<div class="space-y-1.5">
    @if ($label)<label @if ($attributes->get('id')) for="{{ $attributes->get('id') }}" @endif class="block text-sm font-medium text-foreground">{{ $label }}</label>@endif
    <input @disabled($disabled) {{ $attributes->except(['label', 'hint', 'error'])->merge(['class' => 'block w-full rounded-md border-border bg-surface px-3 py-2 text-sm text-foreground placeholder:text-muted/70 focus:border-primary focus:ring-primary disabled:bg-surface-muted']) }}>
    @if ($hint && ! $error)<p class="text-xs text-muted">{{ $hint }}</p>@endif
    @if ($error)<p class="text-xs text-danger">{{ $error }}</p>@endif
</div>
