{{--
    "Try again", when a request could not have its turn in its session
    (App\Http\Middleware\StartSession). Plain on purpose: it is sent before
    the session, the theme or any asset is loaded.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Please try again</title>
    </head>
    <body>
        <main>
            <h1>Please try again</h1>
            <p>{{ $message }}</p>
        </main>
    </body>
</html>
