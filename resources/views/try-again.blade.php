{{--
    "Try again", when a request could not have its turn in its session
    (App\Http\Middleware\StartSession). It is sent before the session is
    read, so it uses the plain layout that needs none
    (resources/views/errors/layout.blade.php).
--}}
@include('errors.layout', [
    'title' => 'Please try again',
    'heading' => 'Please try again',
    'message' => $message,
    'retry' => true,
])
