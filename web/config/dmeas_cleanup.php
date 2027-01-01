<?php

return [
    // Set explicitly for a local exercise. Production never enables these tools.
    'training_tools' => env('APP_ENV') === 'testing' || env('DMEAS_TRAINING_TOOLS', false) === true,
];
