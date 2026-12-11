{{-- Asked for too often (a rate limit). --}}
@include('errors.layout', [
    'title' => 'Please wait a moment',
    'heading' => 'Too many tries',
    'message' => 'That was asked for too many times in a short while. Please wait a minute, then try again.',
    'retry' => true,
])
