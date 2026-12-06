<?php

use App\Providers\AppServiceProvider;
use App\Providers\BrowserTestingServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\PhotoServiceProvider;

return [
    AppServiceProvider::class,
    BrowserTestingServiceProvider::class,
    FortifyServiceProvider::class,
    PhotoServiceProvider::class,
];
