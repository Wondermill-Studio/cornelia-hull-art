{{-- Any other request the site could not accept. --}}
@include('errors.layout', [
    'title' => 'Not available',
    'heading' => 'That could not be done',
    'message' => 'The site could not accept that request. Go back and try again; if it keeps happening, please get in touch.',
])
