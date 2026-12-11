@php
    /*
     * $siteTheme comes from the current request via the `themed` route
     * middleware (public pages). Reading from the request rather than sticky
     * View::share ensures a public page never leaks its theme onto a later
     * studio request in the same process.
     */
    $siteTheme = \App\Http\Middleware\ApplySiteTheme::themeOf(request());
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

        {{-- The site's icon, as files in public/ (docs/development.md, "The site's icon"). --}}
        <link rel="icon" href="/favicon.ico" sizes="48x48">
        <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
        <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png">
        <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
        <link rel="manifest" href="/site.webmanifest">

        {{--
            A page that opens on the theme's hero painting asks for it at
            once (App\Site\HeroScenery). Where pages are not rendered on
            the server (the host), the painting is drawn by the page's
            scripts and would otherwise wait for the last of them. Where
            they are, the picture is in the response and React writes this
            link itself: a second would only repeat it.
        --}}
        @if (($heroScenery = \App\Site\HeroScenery::preload($siteTheme, $page['component'] ?? null)) && ! app(\Inertia\Ssr\SsrState::class)->dispatch())
            <link rel="preload" as="image" type="image/webp" href="{{ $heroScenery }}" fetchpriority="high">
        @endif

        @fonts($siteTheme ? $siteTheme->fontAliases() : ['instrument-sans'])

        @viteReactRefresh
        @vite(array_filter(['resources/css/app.css', $siteTheme?->stylesheet(), 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"]))
        {{--
            Public pages give their title, description, own address, picture
            for link previews and "noindex" as the `meta` prop
            (App\Site\PublicPage), so they are in the first response even
            where pages are not rendered on the server: a search engine or
            a link preview runs no scripts. The page's <Head> takes them
            over once it runs (resources/js/layouts/public-layout.tsx, the
            same head-key on each). Every value is escaped here.
        --}}
        @php
            $meta = data_get($page, 'props.meta');
            $meta = is_array($meta) ? $meta : [];
            $metaTitle = is_string($meta['title'] ?? null) && $meta['title'] !== '' ? $meta['title'] : null;
            $metaDescription = is_string($meta['description'] ?? null) && $meta['description'] !== '' ? $meta['description'] : null;
            $metaCanonical = is_string($meta['canonical'] ?? null) ? $meta['canonical'] : null;
            $metaRobots = is_string($meta['robots'] ?? null) ? $meta['robots'] : null;
            $metaImage = is_array($meta['image'] ?? null) && is_string($meta['image']['url'] ?? null) ? $meta['image'] : null;
        @endphp
        <x-inertia::head>
            <title>{{ $metaTitle ?? config('app.name', 'Laravel') }}</title>
            @if ($metaDescription)
                <meta name="description" content="{{ $metaDescription }}" data-inertia="description">
            @endif
            @if ($metaRobots)
                <meta name="robots" content="{{ $metaRobots }}" data-inertia="robots">
            @endif
            @if ($siteTheme && $metaTitle)
                @if ($metaCanonical)
                    <link rel="canonical" href="{{ $metaCanonical }}" data-inertia="canonical">
                    <meta property="og:url" content="{{ $metaCanonical }}" data-inertia="og:url">
                @endif
                <meta property="og:type" content="website" data-inertia="og:type">
                <meta property="og:site_name" content="{{ \App\Site\PublicPage::siteName() }}" data-inertia="og:site_name">
                <meta property="og:title" content="{{ $metaTitle }}" data-inertia="og:title">
                @if ($metaDescription)
                    <meta property="og:description" content="{{ $metaDescription }}" data-inertia="og:description">
                @endif
                @if ($metaImage)
                    <meta property="og:image" content="{{ $metaImage['url'] }}" data-inertia="og:image">
                    <meta property="og:image:width" content="{{ (int) ($metaImage['width'] ?? 0) }}" data-inertia="og:image:width">
                    <meta property="og:image:height" content="{{ (int) ($metaImage['height'] ?? 0) }}" data-inertia="og:image:height">
                    <meta property="og:image:alt" content="{{ (string) ($metaImage['alt'] ?? '') }}" data-inertia="og:image:alt">
                @endif
                <meta name="twitter:card" content="{{ $metaImage ? 'summary_large_image' : 'summary' }}" data-inertia="twitter:card">
                <meta name="twitter:title" content="{{ $metaTitle }}" data-inertia="twitter:title">
                @if ($metaDescription)
                    <meta name="twitter:description" content="{{ $metaDescription }}" data-inertia="twitter:description">
                @endif
                @if ($metaImage)
                    <meta name="twitter:image" content="{{ $metaImage['url'] }}" data-inertia="twitter:image">
                    <meta name="twitter:image:alt" content="{{ (string) ($metaImage['alt'] ?? '') }}" data-inertia="twitter:image:alt">
                @endif
            @endif
        </x-inertia::head>
    </head>
    <body @class(['antialiased', 'font-body' => $siteTheme, 'font-sans' => ! $siteTheme])>
        {{--
            Where pages are not rendered on the server (the host has no
            Node; only the development site renders them), the page is
            drawn by its scripts, and without them there would be nothing
            here at all. Say so plainly, in the theme's colours. The head
            above is complete either way.
        --}}
        @unless (app(\Inertia\Ssr\SsrState::class)->dispatch())
            <noscript>
                <p class="mx-auto max-w-xl px-6 py-16 text-center text-foreground">
                    This site needs JavaScript to show its pages. Please turn on JavaScript in your browser, then load this page again.
                </p>
            </noscript>
        @endunless
        <x-inertia::app />
    </body>
</html>
