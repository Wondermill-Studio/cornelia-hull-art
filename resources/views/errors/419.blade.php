{{-- A form sent from a page that had stood open past its session, outside the site's own pages. --}}
@include('errors.layout', [
    'title' => 'Please send that again',
    'heading' => 'This page had been open a long time',
    'message' => 'For your safety, what you sent was not accepted. Go back to the page, load it again and send it once more.',
])
