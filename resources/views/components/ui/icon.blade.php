@props(['name', 'size' => '5'])

@php
    $sizes = [
        '3.5' => ['class' => 'size-3.5', 'value' => '14'],
        '4' => ['class' => 'size-4', 'value' => '16'],
        '4.5' => ['class' => 'size-[18px]', 'value' => '18'],
        '5' => ['class' => 'size-5', 'value' => '20'],
        '6' => ['class' => 'size-6', 'value' => '24'],
    ];
    $iconSize = $sizes[$size] ?? $sizes['5'];

    $paths = [
        'home' => '<path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1V10Z"/><path d="M8 21v-6h8v6"/>',
        'scorecard' => '<path d="M4 19V5m0 14h16"/><path d="m7 15 3-4 3 2 5-7"/>',
        'accounts' => '<path d="M5 4h14v16H5z"/><path d="M8 8h8M8 12h8M8 16h5"/>',
        'indicators' => '<path d="M4 19V5m0 14h16"/><path d="m7 15 3-5 3 2 4-6"/><path d="M17 6h-3m3 0v3"/>',
        'sources' => '<ellipse cx="12" cy="5" rx="7" ry="3"/><path d="M5 5v7c0 1.7 3.1 3 7 3s7-1.3 7-3V5M5 12v7c0 1.7 3.1 3 7 3s7-1.3 7-3v-7"/>',
        'plug' => '<path d="M9 7V3m6 4V3M7 7h10v3a5 5 0 0 1-10 0V7Z"/><path d="M12 15v6m-4 0h8"/>',
        'crosswalks' => '<path d="M7 7h10M7 17h10"/><path d="m14 4 3 3-3 3M10 14l-3 3 3 3"/>',
        'releases' => '<path d="M6 3h9l3 3v15H6z"/><path d="M15 3v4h4M9 12h6M9 16h6"/>',
        'governance' => '<path d="m12 3 8 3v5c0 5-3.4 8.4-8 10-4.6-1.6-8-5-8-10V6l8-3Z"/><path d="m8.5 12 2.2 2.2 4.8-5"/>',
        'review' => '<path d="M4 5h16v14H4z"/><path d="M8 9h8M8 13h5"/><path d="m15 17 2 2 4-4"/>',
        'simulator' => '<path d="M4 6h16M4 12h16M4 18h16"/><circle cx="9" cy="6" r="2"/><circle cx="15" cy="12" r="2"/><circle cx="11" cy="18" r="2"/>',
        'settings' => '<path d="M12 15.5a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7Z"/><path d="m19.4 15 .1.1a2 2 0 0 1-2.8 2.8l-.1-.1a2 2 0 0 0-3.4 1.4v.3a2 2 0 0 1-4 0v-.2a2 2 0 0 0-3.4-1.5l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1A2 2 0 0 0 3.7 12a2 2 0 0 0-.3-1.1l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1A2 2 0 0 0 9.6 6.7a2 2 0 0 0 .1-1v-.2a2 2 0 0 1 4 0v.2a2 2 0 0 0 3.4 1.5l.1-.1A2 2 0 1 1 20 9.9l-.1.1A2 2 0 0 0 19.4 15Z"/>',
        'search' => '<circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 5 5"/>',
        'notifications' => '<path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9ZM10 21h4"/>',
        'more-horizontal' => '<circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/>',
        'help' => '<circle cx="12" cy="12" r="9"/><path d="M9.7 9a2.4 2.4 0 1 1 3.9 1.9c-.9.7-1.6 1.1-1.6 2.3"/><path d="M12 16h.01"/>',
        'language' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.2 2.4 3.3 5.4 3.3 9s-1.1 6.6-3.3 9c-2.2-2.4-3.3-5.4-3.3-9S9.8 5.4 12 3Z"/>',
        'menu' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'close' => '<path d="m6 6 12 12M18 6 6 18"/>',
        'chevron-down' => '<path d="m6 9 6 6 6-6"/>',
        'chevron-up' => '<path d="m6 15 6-6 6 6"/>',
        'arrow-left' => '<path d="M20 12H4m7 7-7-7 7-7"/>',
        'arrow-right' => '<path d="M4 12h16M13 5l7 7-7 7"/>',
        'download' => '<path d="M12 3v12m0 0 5-5m-5 5-5-5M5 21h14"/>',
        'upload' => '<path d="M12 21V9m0 0 5 5m-5-5-5 5M5 3h14"/>',
        'save' => '<path d="M5 4h14v16H5z"/><path d="M8 4v6h8V4M8 20v-6h8v6"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'filter' => '<path d="M4 6h16M7 12h10m-7 6h4"/>',
        'external-link' => '<path d="M14 5h5v5M19 5l-8 8"/><path d="M19 13v5a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1h5"/>',
    ];
@endphp

<svg {{ $attributes->merge(['class' => $iconSize['class'].' shrink-0', 'width' => $iconSize['value'], 'height' => $iconSize['value'], 'viewBox' => '0 0 24 24', 'fill' => 'none', 'stroke' => 'currentColor', 'stroke-width' => '1.7', 'stroke-linecap' => 'round', 'stroke-linejoin' => 'round', 'aria-hidden' => 'true']) }}>
    {!! $paths[$name] ?? $paths['accounts'] !!}
</svg>
