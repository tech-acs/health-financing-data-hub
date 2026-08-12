@props(['label' => null])
<div class="space-y-1.5">
    @if ($label)<label @if ($attributes->get('id')) for="{{ $attributes->get('id') }}" @endif class="block text-sm font-medium text-foreground">{{ $label }}</label>@endif
    <textarea {{ $attributes->except('label')->merge(['class' => 'block w-full rounded-md border-border bg-surface px-3 py-2 text-sm text-foreground placeholder:text-muted/70 focus:border-primary focus:ring-primary']) }}>{{ $slot }}</textarea>
</div>
