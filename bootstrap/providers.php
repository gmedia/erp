<?php

use App\Providers\AppServiceProvider;
use App\Providers\AssistantServiceProvider;
use App\Providers\EventServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\SystemHealthServiceProvider;

return [
    AppServiceProvider::class,
    AssistantServiceProvider::class,
    EventServiceProvider::class,
    FortifyServiceProvider::class,
    SystemHealthServiceProvider::class,
];
