<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every shared studio part (resources/js/components/studio) in each of its
 * states, for review and the browser tests. Not served in production.
 */
class ReferenceController extends Controller
{
    public function __invoke(): Response
    {
        abort_if(app()->isProduction(), 404);

        return Inertia::render('studio/reference');
    }
}
