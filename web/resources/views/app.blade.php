<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-bs-theme="{{ ($appearance ?? 'system') == 'dark' ? 'dark' : 'light' }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script>
            (function() {
                const appearance = '{{ $appearance ?? "system" }}';

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.setAttribute('data-bs-theme', 'dark');
                    }
                }
            })();
        </script>

        {{-- Background before the CSS loads (Tabler's light / dark body colours). --}}
        <style>
            html { background-color: #f6f8fb; }
            html[data-bs-theme="dark"] { background-color: #151f2c; }
        </style>

        @if ($brandIcon = \App\Support\Branding::url('icon'))
            {{-- Settings → Branding --}}
            <link rel="icon" href="{{ $brandIcon }}">
            <link rel="apple-touch-icon" href="{{ $brandIcon }}">
        @else
            <link rel="icon" href="/favicon.ico" sizes="any">
            <link rel="icon" href="/favicon.svg" type="image/svg+xml">
            <link rel="apple-touch-icon" href="/apple-touch-icon.png">
        @endif

        @fonts

        @vite(['resources/css/app.css', 'resources/js/app.ts', "resources/js/pages/{$page['component']}.vue"])
        <x-inertia::head>
            <title>{{ config('app.name', 'Junction') }}</title>
        </x-inertia::head>
    </head>
    <body>
        <x-inertia::app />
    </body>
</html>
