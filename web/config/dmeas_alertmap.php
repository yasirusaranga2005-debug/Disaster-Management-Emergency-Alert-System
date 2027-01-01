<?php

return [
    // SMTP is opt-in. Existing alerts are never replayed when enabling it.
    'email' => env('APP_ENV') !== 'testing' && env('DMEAS_ALERT_EMAIL', false) === true,
    // An optional delivery restriction, never an address to redirect someone else's alert to.
    'only' => env('DMEAS_ALERT_EMAIL_ONLY', ''),
    'national' => env('APP_ENV') !== 'testing' && env('DMEAS_LANKA_DIRECTORY', true) === true,
    'hide' => array_filter(array_map('trim', explode(',', (string) env('DMEAS_HIDE_SITES','')))),
];
