@props(['status' => 'neutral', 'label' => null])
@php($colors = ['success' => 'bg-success', 'warning' => 'bg-warning', 'danger' => 'bg-danger', 'info' => 'bg-info', 'neutral' => 'bg-muted'])
<span class="inline-flex items-center gap-2 text-sm text-foreground"><span class="size-2 rounded-full {{ $colors[$status] }}" aria-hidden="true"></span>{{ $label ?? ucfirst($status) }}</span>
