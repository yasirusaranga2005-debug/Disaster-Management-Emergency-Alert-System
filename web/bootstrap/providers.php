<?php

use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    App\Providers\MonitoringServiceProvider::class,
    App\Providers\BrowserPushServiceProvider::class,
    App\Providers\ProfileServiceProvider::class,
];
