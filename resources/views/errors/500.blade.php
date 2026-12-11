{{-- A failure on the server (resources/views/errors/layout.blade.php). --}}
@include('errors.layout', [
    'heading' => 'Something went wrong',
    'message' => 'The site could not show this page just now. Nothing you did caused it. Please try again in a moment.',
    'retry' => true,
])
