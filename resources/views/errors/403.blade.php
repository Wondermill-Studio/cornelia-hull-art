{{-- Refused: not for this person, or not any more. --}}
@include('errors.layout', [
    'title' => 'Not available',
    'heading' => 'This page is not open to you',
    'message' => 'The link may have expired, or the page may be for someone else.',
])
