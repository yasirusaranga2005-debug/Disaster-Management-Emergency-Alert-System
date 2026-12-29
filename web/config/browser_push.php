<?php

return [
    'contact' => env('DMEAS_PUSH_CONTACT', ''),
    'enabled' => env('DMEAS_PUSH_ENABLED', false),
    'file' => storage_path('app/dmeas-private/vapid.enc'),
];
