<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="description" content="Governed health financing evidence for clear, accountable decisions.">
        <title>{{ $title ?? 'Health Financing Data Hub' }}</title>
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700&display=swap" rel="stylesheet" />
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="bg-background font-sans text-foreground antialiased">
        <div class="min-h-screen">
            <header class="border-b border-border bg-surface">
                <div class="mx-auto flex max-w-7xl items-center justify-between gap-4 px-5 py-4 sm:px-8 lg:px-10">
                    <a href="{{ url('/') }}" class="rounded-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" aria-label="Health Financing Data Hub home"><x-application-logo /></a>
                    <x-layout.public-navigation />
                    <div class="flex items-center gap-2">@auth<x-ui.button href="{{ route('dashboard') }}" size="sm">Open workspace</x-ui.button>@else<a href="{{ route('login') }}" class="rounded-md px-3 py-2 text-sm font-semibold text-primary-strong hover:bg-primary-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Sign in</a>@endauth</div>
                </div>
                @php($publicModules = app(\App\Services\PresentationModuleService::class)->navigation())
                <nav class="flex gap-2 overflow-x-auto border-t border-border px-5 py-3 text-sm text-muted lg:hidden" aria-label="Mobile public site navigation"><a href="{{ url('/') }}" wire:navigate wire:current.exact="font-semibold underline underline-offset-4" class="shrink-0 rounded-md px-2 py-1 hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Home</a>@foreach ($publicModules as $module)<a href="{{ route($module['route']) }}" wire:navigate wire:current.exact="font-semibold underline underline-offset-4" class="shrink-0 rounded-md px-2 py-1 hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">{{ $module['label'] }}</a>@endforeach</nav>
            </header>
            <main>{{ $slot }}</main>
        </div>
    </body>
</html>
