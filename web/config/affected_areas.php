<?php

// Coursework examples in metres. These numbers are not operational safety guidance.
// A missing entry asks the reviewer to enter the radius. An officer always confirms it.
return [
    'Earthquake'          => ['Low' => 500, 'Medium' => 1000, 'High' => 2000, 'Critical' => 4000],
    'Flood'               => ['Low' => 250, 'Medium' => 500,  'High' => 1000, 'Critical' => 2000],
    'Fire'                => ['Low' => 100, 'Medium' => 200,  'High' => 400,  'Critical' => 800],
    'Landslide'           => ['Low' => 150, 'Medium' => 300,  'High' => 600,  'Critical' => 1200],
    'Storm'               => ['Low' => 500, 'Medium' => 1000, 'High' => 2000, 'Critical' => 4000],
    'Industrial Accident' => ['Low' => 200, 'Medium' => 400,  'High' => 800,  'Critical' => 1600],
    'Road Accident'       => ['Low' => 50,  'Medium' => 100,  'High' => 200,  'Critical' => 400],
    'Lightning'           => ['Low' => 250, 'Medium' => 500,  'High' => 1000, 'Critical' => 2000],
    // Tsunami and Drought intentionally have no example circle. Review manually.
];
