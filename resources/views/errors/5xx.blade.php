{{-- Any other failure on the server's side. --}}
@include('errors.layout', [
    'heading' => 'Something went wrong',
    'message' => 'The site could not show this page just now. Nothing you did caused it. Please try again in a moment.',
    'retry' => true,
])
