<?php

use App\Providers\AppServiceProvider;
use Laravel\Boost\BoostServiceProvider;

return [
    \App\Providers\PiM10R4ServiceProvider::class,
    AppServiceProvider::class,
    BoostServiceProvider::class,
];
