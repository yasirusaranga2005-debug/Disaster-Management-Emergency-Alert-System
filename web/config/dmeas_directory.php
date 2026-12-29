<?php

// In normal use the directory omits sample destinations. The test suite uses drill fixtures.
return [
    'show_examples' => env('DMEAS_SHOW_SAMPLE_RESOURCES', env('APP_ENV') === 'testing'),
];
