<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"  @class(['dark' => ($appearance ?? 'system') == 'dark'])>
    <head>
        <meta charset="utf-8">
        {{--
            viewport-fit=cover is scoped to the mobile app page tree only (served inside the
            Capacitor shell) — it makes content extend edge-to-edge under the notch/status
            bar via env(safe-area-inset-*), which the mobile layout accounts for. Applying it
            site-wide would also affect the regular desktop-styled pages when viewed on a
            phone browser, and those aren't built with safe-area padding.
        --}}
        <meta name="viewport" content="width=device-width, initial-scale=1{{ request()->is('app', 'app/*') ? ', viewport-fit=cover' : '' }}">

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script>
            (function() {
                const appearance = '{{ $appearance ?? "system" }}';

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }
            })();
        </script>

        {{-- Inline style to set the HTML background color based on our theme in app.css --}}
        <style>
            html {
                background-color: oklch(1 0 0);
            }

            html.dark {
                background-color: oklch(0.145 0 0);
            }
        </style>

        <title data-inertia>{{ config('app.name', 'Laravel') }}</title>

        {{-- Rendered server-side so crawlers see it without running JS; collapses ?ref=... variants. --}}
        @if (request()->routeIs('register'))
            <link rel="canonical" href="https://app.project-console.com/register" />
        @elseif (request()->routeIs('login'))
            <link rel="canonical" href="https://app.project-console.com/login" />
            <meta name="robots" content="noindex, nofollow">
        @endif

        <link rel="icon" href="/icon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=plus-jakarta-sans:400,500,600,700,800,900" rel="stylesheet" />

        @vite(['resources/js/app.ts', "resources/js/pages/{$page['component']}.vue"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
