<?php

return [
    // Use only a trusted, self-hosted car-profile OSRM on the IPv4 loopback interface.
    'local_osrm' => env('DMEAS_LOCAL_OSRM', false) === true,
    'osrm_port' => env('DMEAS_OSRM_PORT', 5000),
];
