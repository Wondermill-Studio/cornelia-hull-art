<?php

use App\Providers\AppServiceProvider;
use App\Providers\BrowserTestingServiceProvider;
use App\Providers\FortifyServiceProvider;

return [
    AppServiceProvider::class,
    BrowserTestingServiceProvider::class,
    FortifyServiceProvider::class,
];
