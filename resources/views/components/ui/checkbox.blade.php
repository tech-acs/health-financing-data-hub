@props(['label' => null])
<label class="inline-flex items-center gap-2 text-sm text-foreground"><input type="checkbox" {{ $attributes->merge(['class' => 'rounded border-border text-primary focus:ring-primary']) }}> @if ($label)<span>{{ $label }}</span>@endif</label>
