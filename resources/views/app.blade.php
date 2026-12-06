@php
    /*
     * $siteTheme is shared by the `themed` route middleware (public pages).
     * Themed pages take colours, fonts and light/dark from the theme; studio
     * pages keep the neutral palette and the visitor's appearance setting.
     */
    $siteTheme ??= null;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"
    @if ($siteTheme)
        data-theme="{{ $siteTheme->slug }}" data-scheme="{{ $siteTheme->scheme }}"
    @else
        @class(['dark' => ($appearance ?? 'system') == 'dark'])
    @endif
>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        @if ($siteTheme)
            <meta name="color-scheme" content="{{ $siteTheme->scheme }}">

            {{-- Paint the theme's background before the stylesheets load --}}
            <style>
                html {
                    background-color: {{ $siteTheme->background }};
                }
            </style>
        @else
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
        @endif

        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        @fonts($siteTheme ? $siteTheme->fontAliases() : ['instrument-sans'])

        @viteReactRefresh
        @vite(array_filter(['resources/css/app.css', $siteTheme?->stylesheet(), 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"]))
        {{--
            Public pages give their title and description as the `meta`
            prop (App\Site\PublicPage), so they are in the first response
            even where pages are not rendered on the server. The page's
            <Head> takes them over once it runs (head-key "description").
        --}}
        <x-inertia::head>
            <title>{{ data_get($page, 'props.meta.title') ?: config('app.name', 'Laravel') }}</title>
            @if (is_string($description = data_get($page, 'props.meta.description')) && $description !== '')
                <meta name="description" content="{{ $description }}" data-inertia="description">
            @endif
        </x-inertia::head>
    </head>
    <body @class(['antialiased', 'font-body' => $siteTheme, 'font-sans' => ! $siteTheme])>
        <x-inertia::app />
    </body>
</html>
