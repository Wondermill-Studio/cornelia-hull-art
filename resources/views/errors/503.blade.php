{{-- Maintenance (php artisan down), or a moment when the site cannot answer. --}}
@include('errors.layout', [
    'title' => 'Back shortly',
    'heading' => 'Back in a little while',
    'message' => 'The site is being looked after and will be back soon. Please try again in a few minutes.',
    'retry' => true,
])
