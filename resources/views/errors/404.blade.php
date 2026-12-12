{{-- Nothing at this address, where the themed "not found" page does not apply (App\Site\ThemedNotFound). --}}
@include('errors.layout', [
    'title' => 'Not found',
    'heading' => 'This page is not here',
    'message' => 'The address may be mistyped, or what was here is no longer on the site.',
])
