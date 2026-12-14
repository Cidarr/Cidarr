@php
    $resolvedAppearance = in_array($appearance ?? 'system', ['light', 'dark', 'system'], true)
        ? ($appearance ?? 'system')
        : 'system';
    $instanceName = $page['props']['instanceName'] ?? null;
    $appTitle = is_string($instanceName) && trim($instanceName) !== ''
        ? $instanceName
        : config('app.name', 'Cidarr');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => $resolvedAppearance === 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <script>
            (function() {
                const appearance = @json($resolvedAppearance);

                if (appearance === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches) {
                    document.documentElement.classList.add('dark');
                }
            })();
        </script>

        <style>
            html {
                background-color: #f5f7fa;
            }

            html.dark {
                background-color: #202020;
            }
        </style>

        <link rel="icon" href="/favicon.svg" type="image/svg+xml">

        @vite(['resources/css/app.css', 'resources/js/app.ts', "resources/js/pages/{$page['component']}.vue"])
        <x-inertia::head>
            <title>{{ $appTitle }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
