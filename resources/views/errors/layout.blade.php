{{--
    The plain pages for a request that fails or is refused where nothing of
    the application can be counted on: a server error, maintenance, a turn
    that could not be had, and any refusal answered outside the site's own
    pages (App\Http\ProblemPages says which is used when). One layout; each
    status's view gives it words.

    It needs no database, no session and no script: the theme is the one
    the visitor chose (a cookie holding only its name) or the registry's
    default (config/site.php), never the default saved in Site settings.
    With the built stylesheets it wears that theme, modelled on the site's
    "not found" page (resources/js/pages/site/not-found.tsx); if they
    cannot be had either, the few rules below still give a readable page in
    the theme's own background.

    $heading and $message are required. $retry offers "Try again" (the
    same address, for a reading request only); $title is the tab's title.
--}}
@php
    use App\Site\PublicPage;
    use App\Support\Theme;
    use App\Support\Themes;
    use Illuminate\Foundation\Vite;

    $registry = (array) config('site.themes', []);
    $chosen = request()->cookies->get(Themes::COOKIE);
    $slug = is_string($chosen) && isset($registry[$chosen]) ? $chosen : (string) config('site.default_theme');
    $theme = isset($registry[$slug]) ? Theme::fromConfig($slug, (array) $registry[$slug]) : null;

    // The stylesheets and fonts, if the build can be read. Never a reason
    // for this page to fail too.
    $assets = '';

    if ($theme !== null) {
        try {
            $assets = app(Vite::class)->fonts($theme->fontAliases())
                .app(Vite::class)(['resources/css/app.css', $theme->stylesheet()]);
        } catch (\Throwable) {
            $assets = '';
        }
    }

    $siteName = PublicPage::siteName();
    $retry = ($retry ?? false) && request()->isMethodSafe();
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"
    @if ($theme) data-theme="{{ $theme->slug }}" data-scheme="{{ $theme->scheme }}" @endif
>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        @if ($theme)
            <meta name="color-scheme" content="{{ $theme->colorScheme() }}">
            <meta name="darkreader-lock">
        @endif
        <title>{{ $title ?? $heading }} · {{ $siteName }}</title>

        {{-- Enough to be read without any stylesheet; colours are the
             browser's own for the theme's scheme, on the theme's background. --}}
        <style>
            html {
                @if ($theme)
                    color-scheme: {{ $theme->colorScheme() }};
                    background-color: {{ $theme->background }};
                @endif
                color: CanvasText;
                font-family: system-ui, sans-serif;
                line-height: 1.6;
            }

            body {
                margin: 0;
            }

            .problem-page {
                box-sizing: border-box;
                max-width: 48rem;
                margin: 0 auto;
                padding: 2rem 1.25rem 6rem;
                text-align: center;
            }

            .problem-page nav {
                margin-top: 1.5rem;
            }

            .problem-page nav a + a {
                margin-left: 1.75rem;
            }
        </style>

        <link rel="icon" href="/favicon.ico" sizes="48x48">
        <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">

        {!! $assets !!}
    </head>
    <body @class(['antialiased', 'font-body bg-background text-foreground' => $theme !== null])>
        <div class="problem-page flex min-h-svh flex-col">
            <p class="font-heading text-h3">
                <a href="/" class="underline-offset-4 outline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-ring">{{ $siteName }}</a>
            </p>
            <main class="flex flex-col items-center gap-5 pt-16 lg:pt-24">
                <h1 class="text-h1 text-balance">{{ $heading }}</h1>
                <p class="max-w-xl text-body text-muted-foreground">{{ $message }}</p>
                <nav aria-label="What you can do" class="flex flex-wrap justify-center gap-x-7 gap-y-2">
                    @if ($retry)
                        <a href="{{ request()->getRequestUri() }}" class="text-base font-semibold text-link underline-offset-4 outline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-ring">Try again</a>
                    @endif
                    <a href="/" class="text-base font-semibold text-link underline-offset-4 outline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-ring">Home</a>
                </nav>
            </main>
        </div>
    </body>
</html>
